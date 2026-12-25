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

use Newsletter\Mesh\MeshAuditTrail;
use PHPUnit\Framework\TestCase;

final class MeshAuditTrailTest extends TestCase
{
    private string $tmpDir = '';

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'newsletter-mesh-audit-' . bin2hex(random_bytes(4));
        mkdir($this->tmpDir, 0o700, true);
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->tmpDir);
    }

    public function testSignsPersistsVerifiesAndDetectsTampering(): void
    {
        $logPath = $this->tmpDir . DIRECTORY_SEPARATOR . 'audit.jsonl';
        $idPath = $this->tmpDir . DIRECTORY_SEPARATOR . 'identity.json';

        $trail = MeshAuditTrail::create($logPath, $idPath);
        $this->assertTrue($trail->isAvailable());
        $peerId = $trail->peerId();
        $this->assertNotNull($peerId);

        $r1 = $trail->record('123456', 'newsletter.approve', 'control', 'ok', [
            'edition_key' => '2026-12-25',
            'token' => 'secret-value-must-redact',
        ], 1700000000);
        $this->assertIsArray($r1);
        $this->assertSame(1, $r1['seq']);
        $this->assertNotSame('secret-value-must-redact', $r1['metadata']['token']);

        // Reload using persisted Ed25519 identity.
        $reloaded = MeshAuditTrail::create($logPath, $idPath);
        $this->assertSame($peerId, $reloaded->peerId());
        $reloaded->record('123456', 'newsletter.publish.sites', 'control', 'ok', ['targets' => 2], 1700000010);

        $verify = $reloaded->verify();
        $this->assertTrue($verify['ok']);
        $this->assertSame(2, $verify['entries_verified']);
        $this->assertSame($peerId, $verify['signer_peer_id']);

        // Tampering with the log breaks chain verification.
        $raw = (string) file_get_contents($logPath);
        file_put_contents($logPath, str_replace('newsletter.publish.sites', 'newsletter.publish.none', $raw));
        $tampered = $reloaded->verify();
        $this->assertFalse($tampered['ok']);
    }

    public function testRefusesSymlinkIdentityFailSoft(): void
    {
        $real = $this->tmpDir . DIRECTORY_SEPARATOR . 'real.json';
        $link = $this->tmpDir . DIRECTORY_SEPARATOR . 'link.json';
        file_put_contents($real, '{}');
        if (! @symlink($real, $link)) {
            $this->markTestSkipped('Symlinks are not supported in this environment.');
        }

        $trail = MeshAuditTrail::create($this->tmpDir . DIRECTORY_SEPARATOR . 'audit.jsonl', $link);
        $this->assertFalse($trail->isAvailable());
        $this->assertNull($trail->record('1', 'op', 'control', 'ok'));
        $this->assertFalse($trail->verify()['ok']);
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
