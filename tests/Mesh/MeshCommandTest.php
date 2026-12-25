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

use Newsletter\Bot\MeshCommand;
use Newsletter\Mesh\MeshConfig;
use Newsletter\Mesh\MeshRuntime;
use Newsletter\Mesh\RigmeshBridge;
use PHPUnit\Framework\TestCase;

final class MeshCommandTest extends TestCase
{
    private string $tmpDir = '';

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'newsletter-mesh-cmd-' . bin2hex(random_bytes(4));
        mkdir($this->tmpDir, 0o700, true);
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->tmpDir);
    }

    public function testAuthorizationAndSelfTestFormatters(): void
    {
        $cfg = new MeshConfig(enabled: true, ramCache: true, ramMb: 16, peerId: 'cmd-test');
        $bridge = new RigmeshBridge('', 1.0, null, static fn(string $op, array $h, string $p): array => match ($op) {
            'status' => ['ok' => true, 'peer_id' => 'node-a', 'os_env' => 'linux-native'],
            default => ['ok' => false, 'offline' => true, 'error' => 'offline'],
        });

        $runtime = MeshRuntime::create($cfg, $this->tmpDir, '999999999', null, null, null, null, $bridge);
        $cmd = new MeshCommand($runtime);

        $this->assertTrue($cmd->authorize('backup', null, false, '999999999', true, false)['allowed']);
        $this->assertFalse($cmd->authorize('backup', null, false, '111111111', true, true)['allowed']);
        $this->assertFalse($cmd->authorize('shards', null, true, '111111111', true, true)['allowed']);
        $this->assertTrue($cmd->authorize('shards', null, false, '111111111', true, true)['allowed']);
        $this->assertFalse($cmd->authorize('job', 'submit', false, '111111111', true, true)['allowed']);
        $this->assertFalse($cmd->authorize('job', 'cancel', false, '111111111', true, true)['allowed']);
        $this->assertTrue($cmd->authorize('job', 'status', false, '111111111', true, true)['allowed']);
        $this->assertFalse($cmd->authorize('status', null, false, '111111111', false, false)['allowed']);
        $this->assertTrue($cmd->authorize('status', null, false, '999999999', false, false)['allowed']);

        $reg = $runtime->registerLocalShard(3, 42.5, 'ready');
        $this->assertSame(0, $reg['shard_id']);
        $hb = $runtime->heartbeatLocalShard(4, 38.0, 'ready');
        $this->assertSame(4, $hb['guild_count']);

        $report = null;
        $runtime->runSelfTest()->then(static function (array $r) use (&$report): void {
            $report = $r;
        });

        $this->assertIsArray($report);
        $this->assertTrue($report['ok']);
        $this->assertSame('pass', $report['overall']);

        $formatted = MeshCommand::formatSelfTestReport($report);
        $this->assertSame('Rigmesh self-test', $formatted['title']);
        $this->assertNotEmpty($formatted['fields']);

        $stats = $runtime->cacheFactory()?->stats();
        $this->assertIsArray($stats);
        $this->assertCount(6, MeshCommand::formatCacheStats($stats));

        $runtime->shutdown();
    }

    public function testRunBackupAllowsOnlyAllowlistedFiles(): void
    {
        $varDir = $this->tmpDir . DIRECTORY_SEPARATOR . 'var';
        mkdir($varDir, 0o700, true);
        $statePath = $varDir . DIRECTORY_SEPARATOR . 'state.json';
        $activityPath = $varDir . DIRECTORY_SEPARATOR . 'discord-activity.jsonl';
        file_put_contents($statePath, '{"editions":{}}');
        file_put_contents($activityPath, "{\"type\":\"message\"}\n");

        $cfg = new MeshConfig(enabled: true, ramCache: false, peerId: 'bak-test');
        $runtime = MeshRuntime::create($cfg, $this->tmpDir, '123', $statePath, $activityPath);
        $runtime->auditTrail()->record('123', 'newsletter.approve', 'control', 'ok', ['edition_key' => '2026-12-25']);

        $res = $runtime->runBackup();
        $this->assertTrue($res['ok']);
        $this->assertSame(['discord-activity.jsonl', 'rigmesh-audit.jsonl', 'state.json'], $res['files_included']);

        $runtime->shutdown();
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
