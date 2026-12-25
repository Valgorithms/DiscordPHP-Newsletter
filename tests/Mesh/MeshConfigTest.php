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

use Newsletter\Mesh\MeshConfig;
use PHPUnit\Framework\TestCase;

final class MeshConfigTest extends TestCase
{
    public function testDefaultsAndClamping(): void
    {
        $cfg = MeshConfig::fromArray([
            'ram_mb' => 99999,
            'shard_count' => 2,
            'shard_id' => 9,
            'peer_id' => '192.0.2.10',
            'timeout_seconds' => 99.0,
        ], []);

        $this->assertTrue($cfg->enabled);
        $this->assertTrue($cfg->ramCache);
        $this->assertSame(MeshConfig::MAX_RAM_MB, $cfg->ramMb);
        $this->assertSame(2, $cfg->shardCount);
        $this->assertSame(1, $cfg->shardId);
        $this->assertSame(MeshConfig::DEFAULT_PEER_ID, $cfg->peerId);
        $this->assertSame(MeshConfig::MAX_TIMEOUT_SECONDS, $cfg->timeoutSeconds);
    }

    public function testEnvOverridesArrayAndSanitizedArrayOmitsPaths(): void
    {
        $cfg = MeshConfig::fromArray([
            'enabled' => true,
            'ram_cache' => true,
            'ram_mb' => 256,
            'state_dir' => '/tmp/from-array',
            'peer_id' => 'array-peer',
            'timeout_seconds' => 5.0,
        ], [
            'RIGMESH_ENABLED' => 'false',
            'RIGMESH_RAM_CACHE' => '0',
            'RIGMESH_RAM_MB' => '4',
            'RIGMESH_STATE_DIR' => '/tmp/from-env',
            'RIGMESH_PEER_ID' => 'newsletter-node-1',
            'RIGMESH_SHARD_COUNT' => '4',
            'RIGMESH_SHARD_ID' => '2',
            'RIGMESH_TIMEOUT_SECONDS' => '0.01',
        ]);

        $this->assertFalse($cfg->enabled);
        $this->assertFalse($cfg->ramCache);
        $this->assertSame(MeshConfig::MIN_RAM_MB, $cfg->ramMb);
        $this->assertSame('/tmp/from-env', $cfg->stateDir);
        $this->assertSame('newsletter-node-1', $cfg->peerId);
        $this->assertSame(4, $cfg->shardCount);
        $this->assertSame(2, $cfg->shardId);
        $this->assertSame(MeshConfig::MIN_TIMEOUT_SECONDS, $cfg->timeoutSeconds);

        $sanitized = $cfg->toSanitizedArray();
        $this->assertArrayNotHasKey('state_dir', $sanitized);
        $this->assertTrue($sanitized['state_dir_configured']);
    }

    public function testRejectsTraversalPeerId(): void
    {
        $cfg = MeshConfig::fromArray(['peer_id' => '../escape'], []);
        $this->assertSame(MeshConfig::DEFAULT_PEER_ID, $cfg->peerId);
    }

    public function testIpcStatePrecedenceAndDefaultStateDir(): void
    {
        $cfg = MeshConfig::fromArray(['state_dir' => '/tmp/from-array'], [
            'RIGMESH_STATE_DIR' => '/tmp/from-state-dir',
            'RIGMESH_IPC_STATE' => '/tmp/from-ipc-state',
        ]);
        $this->assertSame('/tmp/from-ipc-state', $cfg->stateDir);

        if (PHP_OS_FAMILY === 'Windows') {
            $this->assertSame('C:\\AppData\\Rigmesh\\state', MeshConfig::defaultStateDir([
                'LOCALAPPDATA' => 'C:\\AppData',
            ]));
            $this->assertSame('C:\\Profile\\.rigmesh\\state', MeshConfig::defaultStateDir([
                'USERPROFILE' => 'C:\\Profile',
            ]));
        } else {
            $this->assertSame('/tmp/xdg-cfg/rigmesh/state', MeshConfig::defaultStateDir([
                'XDG_CONFIG_HOME' => '/tmp/xdg-cfg',
                'HOME' => '/tmp/home-user',
            ]));
            $this->assertSame('/tmp/home-user/.config/rigmesh/state', MeshConfig::defaultStateDir([
                'HOME' => '/tmp/home-user',
            ]));
        }
        $this->assertSame('', MeshConfig::defaultStateDir([]));
    }
}
