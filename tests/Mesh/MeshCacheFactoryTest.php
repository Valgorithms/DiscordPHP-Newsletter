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

use Newsletter\Mesh\MeshCacheFactory;
use Newsletter\Mesh\MeshConfig;
use PHPUnit\Framework\TestCase;
use Valgorithms\Rigmesh\Protocol\Enum\Provenance;
use Valgorithms\Rigmesh\Ram\MemoryPressureMonitor;

final class MeshCacheFactoryTest extends TestCase
{
    private string $tmpDir = '';

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'newsletter-mesh-cache-' . bin2hex(random_bytes(4));
        mkdir($this->tmpDir, 0o700, true);
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->tmpDir);
    }

    public function testCacheConfigDisablesDoubleCompressionAndSelfTestPasses(): void
    {
        $cfg = new MeshConfig(ramMb: 16, peerId: 'cache-test');
        $monitor = new MemoryPressureMonitor(20.0, static fn(): array => [
            'total_bytes' => 1024 * 1024 * 1024,
            'free_bytes' => 512 * 1024 * 1024,
            'provenance' => Provenance::Simulated,
        ]);

        $factory = MeshCacheFactory::create($cfg, $this->tmpDir . DIRECTORY_SEPARATOR . 'spill', null, $monitor);

        $this->assertFalse($factory->cacheConfig()->compress);
        $this->assertFalse($factory->cacheConfig()->sweep);
        $this->assertSame(':', $factory->cacheConfig()->separator);
        $this->assertTrue($factory->hasSpillStore());

        $report = null;
        $factory->selfTest()->then(static function (array $r) use (&$report): void {
            $report = $r;
        });

        $this->assertIsArray($report);
        $this->assertTrue($report['ok']);
        $this->assertSame('pass', $report['status']);
        $this->assertTrue($report['roundtrip_match']);
        $this->assertTrue($report['deleted']);

        $stats = $factory->stats();
        $this->assertSame(16 * 1024 * 1024, $stats['capacity_bytes']);
        $this->assertFalse($stats['under_pressure']);
        $this->assertFalse($stats['discord_compress_flag']);

        $factory->close();
        $afterClose = null;
        $factory->selfTest()->then(static function (array $r) use (&$afterClose): void {
            $afterClose = $r;
        });
        $this->assertFalse($afterClose['ok']);
    }

    public function testSymlinkSpillDirectoryIsRefusedFailSoft(): void
    {
        $target = $this->tmpDir . DIRECTORY_SEPARATOR . 'real';
        $link = $this->tmpDir . DIRECTORY_SEPARATOR . 'spill-link';
        mkdir($target, 0o700, true);
        if (! @symlink($target, $link)) {
            $this->markTestSkipped('Symlinks are not supported in this environment.');
        }

        $factory = MeshCacheFactory::create(new MeshConfig(ramMb: 16), $link);
        $this->assertFalse($factory->hasSpillStore());

        $report = null;
        $factory->selfTest()->then(static function (array $r) use (&$report): void {
            $report = $r;
        });
        $this->assertTrue($report['ok']);
        $factory->close();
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
