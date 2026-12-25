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

use Newsletter\Mesh\MeshStateBackup;
use PHPUnit\Framework\TestCase;

final class MeshStateBackupTest extends TestCase
{
    private string $tmpDir = '';

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'newsletter-mesh-backup-' . bin2hex(random_bytes(4));
        mkdir($this->tmpDir, 0o700, true);
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->tmpDir);
    }

    public function testStrictAllowlistExcludesSecretsAndSymlinks(): void
    {
        $src = $this->tmpDir . DIRECTORY_SEPARATOR . 'src';
        $bak = $this->tmpDir . DIRECTORY_SEPARATOR . 'backups';
        mkdir($src, 0o700, true);

        $statePath = $src . DIRECTORY_SEPARATOR . 'state.json';
        $activityPath = $src . DIRECTORY_SEPARATOR . 'discord-activity.jsonl';
        $auditPath = $src . DIRECTORY_SEPARATOR . 'rigmesh-audit.jsonl';
        $envPath = $src . DIRECTORY_SEPARATOR . '.env';
        $configPath = $src . DIRECTORY_SEPARATOR . 'config.json';
        $idPath = $src . DIRECTORY_SEPARATOR . 'rigmesh-identity.json';
        $contextPath = $src . DIRECTORY_SEPARATOR . 'developer-context.json';

        file_put_contents($statePath, '{"editions":{}}');
        file_put_contents($activityPath, "{\"type\":\"message\"}\n");
        file_put_contents($auditPath, "{\"seq\":1}\n");
        file_put_contents($envPath, 'TOKEN=fake-never-backup');
        file_put_contents($configPath, '{"token":"fake-never-backup"}');
        file_put_contents($idPath, '{"secret_key_b64":"fake-never-backup"}');
        file_put_contents($contextPath, '{"facts":[]}');

        $backup = new MeshStateBackup($bak, 'backup-test-peer', 4_194_304);
        $res = $backup->backup([
            'state.json' => $statePath,
            'discord-activity.jsonl' => $activityPath,
            'rigmesh-audit.jsonl' => $auditPath,
            '.env' => $envPath,
            'config.json' => $configPath,
            'rigmesh-identity.json' => $idPath,
            'developer-context.json' => $contextPath,
        ], 'chk-unit-1');

        $this->assertTrue($res['ok']);
        $this->assertTrue($res['committed']);
        $this->assertSame(['discord-activity.jsonl', 'rigmesh-audit.jsonl', 'state.json'], $res['files_included']);
        $this->assertSame(['.env', 'config.json', 'rigmesh-identity.json', 'developer-context.json'], $res['files_skipped']);
        $this->assertSame(['chk-unit-1'], $backup->listCheckpoints());

        $chkDir = $bak . DIRECTORY_SEPARATOR . 'checkpoints' . DIRECTORY_SEPARATOR . 'chk-unit-1';
        $this->assertFileExists($chkDir . DIRECTORY_SEPARATOR . 'state.json');
        $this->assertFileExists($chkDir . DIRECTORY_SEPARATOR . 'discord-activity.jsonl');
        $this->assertFileExists($chkDir . DIRECTORY_SEPARATOR . 'rigmesh-audit.jsonl');
        $this->assertFileExists($chkDir . DIRECTORY_SEPARATOR . MeshStateBackup::COMMIT_MARKER);
        $this->assertFileDoesNotExist($chkDir . DIRECTORY_SEPARATOR . '.env');
        $this->assertFileDoesNotExist($chkDir . DIRECTORY_SEPARATOR . 'config.json');
        $this->assertFileDoesNotExist($chkDir . DIRECTORY_SEPARATOR . 'rigmesh-identity.json');
        $this->assertFileDoesNotExist($chkDir . DIRECTORY_SEPARATOR . 'developer-context.json');

        $self = $backup->selfTest();
        $this->assertTrue($self['ok']);
        $this->assertTrue($self['secrets_excluded']);
        $this->assertTrue($self['state_backed_up']);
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
