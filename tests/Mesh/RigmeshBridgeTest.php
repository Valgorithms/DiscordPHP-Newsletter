<?php

declare(strict_types=1);

/*
 * This file is a part of the DiscordPHP-Newsletter project.
 *
 * Copyright (c) 2026-present Valithor Obsidion <valithor@discordphp.org>
 *
 * This file is subject to the MIT license that is bundled
 * with this source code in the LICENSE.md file.
 */

namespace Tests\Mesh;

use Newsletter\Mesh\RigmeshBridge;
use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use React\Socket\ConnectionInterface;
use React\Socket\SocketServer;
use Valgorithms\Rigmesh\Protocol\Framing\Frame;
use Valgorithms\Rigmesh\Protocol\Framing\FrameCodec;

final class RigmeshBridgeTest extends TestCase
{
    private string $tmpDir = '';

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'newsletter-mesh-ipc-' . bin2hex(random_bytes(4));
        mkdir($this->tmpDir, 0o700, true);
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->tmpDir);
    }

    public function testLoopbackRm01RoundtripAndTokenRedaction(): void
    {
        $loop = Loop::get();
        $codec = new FrameCodec();
        $token = bin2hex(random_bytes(32));
        $receivedOps = [];

        $server = new SocketServer('127.0.0.1:0', [], $loop);
        $server->on('connection', static function (ConnectionInterface $conn) use ($codec, $token, &$receivedOps): void {
            $buf = '';
            $conn->on('data', static function (string $chunk) use ($conn, &$buf, $codec, $token, &$receivedOps): void {
                $buf .= $chunk;
                $frames = $codec->drain($buf);
                if ($frames === []) {
                    return;
                }
                $req = $frames[0];
                $op = (string) ($req->header['op'] ?? '');
                $receivedOps[] = $op;
                if (($req->header['token'] ?? '') !== $token) {
                    $conn->end($codec->encode(new Frame(['error' => 'unauthorized'])));

                    return;
                }
                if ($op === 'status') {
                    $conn->end($codec->encode(new Frame([
                        'ok' => true,
                        'peer_id' => 'peer_loopback_test',
                        'os_env' => 'linux-native',
                        'network_exposed' => false,
                    ])));

                    return;
                }
                if ($op === 'leak-test') {
                    $conn->end($codec->encode(new Frame(['error' => 'boom with ' . $token])));

                    return;
                }
                $conn->end($codec->encode(new Frame(['error' => 'unknown op: ' . $op])));
            });
        });

        $port = (int) parse_url((string) $server->getAddress(), PHP_URL_PORT);
        file_put_contents($this->tmpDir . DIRECTORY_SEPARATOR . 'ipc-token', $token);
        file_put_contents($this->tmpDir . DIRECTORY_SEPARATOR . 'ipc.json', json_encode([
            'schema' => 'rigmesh.ipc.v1',
            'host' => '127.0.0.1',
            'port' => $port,
            'pid' => (int) getmypid(),
            'token_file' => 'ipc-token',
        ], JSON_THROW_ON_ERROR));

        $bridge = new RigmeshBridge($this->tmpDir, 2.0, $loop);
        $this->assertTrue($bridge->probeAvailable());

        $statusRes = null;
        $peersRes = null;
        $leakRes = null;
        $pending = 3;
        $done = static function () use (&$pending, $server, $loop): void {
            $pending--;
            if ($pending === 0) {
                $server->close();
                $loop->stop();
            }
        };

        $bridge->status()->then(static function (array $r) use (&$statusRes, $done): void {
            $statusRes = $r;
            $done();
        });
        $bridge->peers()->then(static function (array $r) use (&$peersRes, $done): void {
            $peersRes = $r;
            $done();
        });
        $bridge->request('leak-test')->then(static function (array $r) use (&$leakRes, $done): void {
            $leakRes = $r;
            $done();
        });

        $timeoutTimer = $loop->addTimer(2.0, static function () use ($server, $loop): void {
            $server->close();
            $loop->stop();
        });
        $loop->run();
        $loop->cancelTimer($timeoutTimer);

        $this->assertIsArray($statusRes);
        $this->assertTrue($statusRes['ok']);
        $this->assertSame('peer_loopback_test', $statusRes['peer_id']);
        $this->assertArrayNotHasKey('token', $statusRes);

        $this->assertIsArray($peersRes);
        $this->assertTrue($peersRes['ok']);
        $this->assertSame('peers', $peersRes['op']);
        $this->assertSame('peer_loopback_test', $peersRes['peer_id']);

        $this->assertIsArray($leakRes);
        $this->assertFalse($leakRes['ok']);
        $this->assertStringNotContainsString($token, (string) $leakRes['error']);
        $this->assertStringContainsString('[REDACTED_TOKEN]', (string) $leakRes['error']);
        $this->assertContains('status', $receivedOps);
        $this->assertContains('peers', $receivedOps);
    }

    public function testRefusesNonLoopbackHostAndSymlinkedToken(): void
    {
        file_put_contents($this->tmpDir . DIRECTORY_SEPARATOR . 'ipc-token', bin2hex(random_bytes(16)));
        file_put_contents($this->tmpDir . DIRECTORY_SEPARATOR . 'ipc.json', json_encode([
            'schema' => 'rigmesh.ipc.v1',
            'host' => '192.0.2.55',
            'port' => 45120,
            'pid' => 1234,
            'token_file' => 'ipc-token',
        ], JSON_THROW_ON_ERROR));

        $bridge = new RigmeshBridge($this->tmpDir);
        $this->assertFalse($bridge->probeAvailable());

        $res = null;
        $bridge->status()->then(static function (array $r) use (&$res): void {
            $res = $r;
        });
        $this->assertFalse($res['ok']);
        $this->assertTrue($res['offline']);

        $symDir = $this->tmpDir . DIRECTORY_SEPARATOR . 'sym';
        mkdir($symDir, 0o700, true);
        if (@symlink($this->tmpDir . DIRECTORY_SEPARATOR . 'ipc-token', $symDir . DIRECTORY_SEPARATOR . 'ipc-token')) {
            file_put_contents($symDir . DIRECTORY_SEPARATOR . 'ipc.json', json_encode([
                'schema' => 'rigmesh.ipc.v1',
                'host' => '127.0.0.1',
                'port' => 45120,
                'pid' => 1234,
                'token_file' => 'ipc-token',
            ], JSON_THROW_ON_ERROR));
            $symBridge = new RigmeshBridge($symDir);
            $this->assertFalse($symBridge->probeAvailable());
        }
    }

    public function testInjectedTransportSupportsJobsAndRejectsBadOp(): void
    {
        $bridge = new RigmeshBridge('', 1.0, null, static fn(string $op, array $h, string $p): array => [
            'ok' => true,
            'seen_op' => $op,
            'seen_workload' => $h['workload_id'] ?? null,
        ]);

        $jobRes = null;
        $bridge->jobSubmit('verify-build', ['target' => 'demo'])->then(static function (array $r) use (&$jobRes): void {
            $jobRes = $r;
        });
        $this->assertTrue($jobRes['ok']);
        $this->assertSame('job.submit', $jobRes['seen_op']);
        $this->assertSame('verify-build', $jobRes['seen_workload']);

        $badRes = null;
        $bridge->request('bad op with spaces')->then(static function (array $r) use (&$badRes): void {
            $badRes = $r;
        });
        $this->assertFalse($badRes['ok']);
    }

    private function removeTree(string $dir): void
    {
        if (! is_dir($dir) || is_link($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $entry;
            if (is_link($path) || is_file($path)) {
                @unlink($path);
            } elseif (is_dir($path)) {
                $this->removeTree($path);
            }
        }
        @rmdir($dir);
    }
}
