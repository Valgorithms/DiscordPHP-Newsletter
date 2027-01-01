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

namespace Tests;

use Newsletter\Sources\SteamSnapshots;
use Newsletter\Sources\SteamSource;
use Newsletter\StateStore;
use Newsletter\Window;

final class SteamSourceTest extends TestCase
{
    public function testDeltasAreMinutesPlayedBetweenSnapshotsMostPlayedFirst(): void
    {
        $before = ['10' => [100, 'Factorio'], '20' => [50, 'Terraria']];
        $after = ['10' => [130, 'Factorio'], '20' => [140, 'Terraria'], '30' => [15, 'New Game']];

        $this->assertSame([
            '20' => ['minutes' => 90, 'name' => 'Terraria', 'lifetime' => 140],
            '10' => ['minutes' => 30, 'name' => 'Factorio', 'lifetime' => 130],
        ], SteamSource::deltas($before, $after));
    }

    public function testCollectUsesTheSnapshotBeforeTheWindowAndFindsTodaysAchievements(): void
    {
        $tz = new \DateTimeZone('UTC');
        $snapshots = new SteamSnapshots(new StateStore(self::tempFile('state')));
        $snapshots->record(new \DateTimeImmutable('2026-09-26T23:10:00Z'), ['427520' => [600, 'Factorio']]);

        $http = self::fakeHttp([
            'GetOwnedGames' => ['response' => ['games' => [['appid' => 427520, 'name' => 'Factorio', 'playtime_forever' => 685]]]],
            'GetPlayerAchievements' => ['playerstats' => ['achievements' => [
                ['apiname' => 'a', 'name' => 'Steam Age', 'description' => 'Build a steam engine', 'achieved' => 1, 'unlocktime' => strtotime('2026-09-27T15:00:00Z')],
                ['apiname' => 'b', 'name' => 'Old One', 'achieved' => 1, 'unlocktime' => strtotime('2026-01-01T00:00:00Z')],
                ['apiname' => 'c', 'name' => 'Locked', 'achieved' => 0, 'unlocktime' => 0],
            ]]],
        ]);
        $source = new SteamSource($http, 'key', '7656', $snapshots, static fn() => new \DateTimeImmutable('2026-09-27T23:30:00Z'));
        $window = new Window(new \DateTimeImmutable('2026-09-27T00:00:00', $tz), new \DateTimeImmutable('2026-09-27T23:30:00', $tz));

        $report = self::settle($source->collect($window));

        $this->assertSame([
            'Played Factorio for about 1h 25m (11h lifetime)',
            'Unlocked achievement "Steam Age" in Factorio (Build a steam engine)',
        ], $report->highlights);
        $this->assertSame(['games_played' => 1, 'time_played' => '1h 25m', 'achievements' => 1], $report->stats);
        $this->assertStringContainsString('approximate snapshot difference', $report->errors[0]);
    }

    public function testFirstRunExplainsThatThereIsNoBaselineYet(): void
    {
        $snapshots = new SteamSnapshots(new StateStore(self::tempFile('state')));
        $http = self::fakeHttp(['GetOwnedGames' => ['response' => ['games' => [['appid' => 1, 'name' => 'X', 'playtime_forever' => 5]]]]]);
        $source = new SteamSource($http, 'key', '7656', $snapshots, static fn() => new \DateTimeImmutable('2026-09-27T23:30:00Z'));
        $window = new Window(new \DateTimeImmutable('2026-09-27T00:00:00Z'), new \DateTimeImmutable('2026-09-27T23:30:00Z'));

        $report = self::settle($source->collect($window));

        $this->assertTrue($report->isEmpty());
        $this->assertStringContainsString('no earlier playtime snapshot', $report->errors[0]);
        $this->assertNotNull($snapshots->atOrBefore(new \DateTimeImmutable('2026-09-28T00:00:00Z')), 'the live fetch is recorded as a snapshot');
    }

    public function testPastWindowWithoutHistoricalEndpointNeverFetchesCurrentTotals(): void
    {
        $snapshots = new SteamSnapshots(new StateStore(self::tempFile('state')));
        $snapshots->record(new \DateTimeImmutable('2026-09-26T00:00:00Z'), ['1' => [100, 'Game']]);
        $source = new SteamSource(self::fakeHttp([], $log), 'key', 'id', $snapshots, static fn() => new \DateTimeImmutable('2026-09-29T00:00:00Z'));
        $report = self::settle($source->collect(new Window(new \DateTimeImmutable('2026-09-27T00:00:00Z'), new \DateTimeImmutable('2026-09-28T00:00:00Z'))));
        self::assertSame([], $log);
        self::assertSame([], $report->highlights);
        self::assertStringContainsString('No historical end snapshot', $report->errors[0]);
    }

    public function testPastWindowDoesNotUseASnapshotAfterItsEnd(): void
    {
        $snapshots = new SteamSnapshots(new StateStore(self::tempFile('state')));
        $snapshots->record(new \DateTimeImmutable('2026-09-27T00:00:00Z'), ['1' => [100, 'Game']]);
        $snapshots->record(new \DateTimeImmutable('2026-09-27T23:50:00Z'), ['1' => [120, 'Game']]);
        $snapshots->record(new \DateTimeImmutable('2026-09-28T00:10:00Z'), ['1' => [900, 'Game']]);
        $source = new SteamSource(self::fakeHttp(['GetPlayerAchievements' => ['playerstats' => ['achievements' => []]]], $log), 'key', 'id', $snapshots, static fn() => new \DateTimeImmutable('2026-09-29T00:00:00Z'));
        $report = self::settle($source->collect(new Window(new \DateTimeImmutable('2026-09-27T00:00:00Z'), new \DateTimeImmutable('2026-09-28T00:00:00Z'))));
        self::assertStringContainsString('20m', $report->highlights[0]);
        self::assertStringContainsString('approximate snapshot difference', $report->errors[0]);
        self::assertEmpty(array_filter($log, static fn($url) => str_contains($url, 'GetOwnedGames')));
    }

    public function testPrivateProfileBecomesAnError(): void
    {
        $source = new SteamSource(self::fakeHttp(['GetOwnedGames' => ['response' => []]]), 'k', 'id', new SteamSnapshots(new StateStore(self::tempFile('state'))));
        $report = self::settle($source->collect(new Window(new \DateTimeImmutable('-1 hour'), new \DateTimeImmutable())));

        $this->assertStringContainsString('Public', $report->errors[0]);
    }

    public function testCompactsLegacySnapshotsLosslesslyWithMassiveSizeReduction(): void
    {
        $path = self::tempFile('state-compact');
        $legacyGames = [];
        for ($i = 1; $i <= 300; $i++) {
            $legacyGames[(string) (10000 + $i)] = [$i % 5 === 0 ? 120 : 0, "Sample Game Title Number {$i}"];
        }
        $legacySnapshots = [];
        $baseTime = new \DateTimeImmutable('2026-09-25T00:00:00Z');
        for ($h = 0; $h < 24; $h++) {
            $games = $legacyGames;
            if ($h >= 12) {
                $games['10005'][0] = 180; // +60m played at hour 12
                $games['99999'] = [45, 'Mid-Window Purchase'];
            }
            $legacySnapshots[] = ['at' => $baseTime->modify("+{$h} hours")->format(DATE_ATOM), 'games' => $games];
        }
        file_put_contents($path, json_encode(['steam' => ['snapshots' => $legacySnapshots]], JSON_PRETTY_PRINT));
        $legacySize = (int) filesize($path);

        $state = new StateStore($path);
        $snapshots = new SteamSnapshots($state);
        $this->assertTrue($snapshots->compact());
        $this->assertFalse($snapshots->compact(), 'already compact on second call');
        clearstatcache(true, $path);
        $compactSize = (int) filesize($path);

        $this->assertLessThan($legacySize * 0.1, $compactSize, "Expected >90% reduction ({$legacySize} -> {$compactSize})");

        $reloaded = new SteamSnapshots(new StateStore($path));
        $before = $reloaded->atOrBefore(new \DateTimeImmutable('2026-09-25T06:00:00Z'));
        $after = $reloaded->atOrBefore(new \DateTimeImmutable('2026-09-25T20:00:00Z'));
        $this->assertNotNull($before);
        $this->assertNotNull($after);
        $this->assertCount(300, $before['games']);
        $this->assertSame([0, 'Sample Game Title Number 1'], $before['games']['10001']);
        $this->assertArrayNotHasKey('99999', $before['games'], 'mid-window game absent at baseline stays absent');
        $this->assertSame([180, 'Sample Game Title Number 5'], $after['games']['10005']);
        $this->assertSame([
            '10005' => ['minutes' => 60, 'name' => 'Sample Game Title Number 5', 'lifetime' => 180],
        ], SteamSource::deltas($before['games'], $after['games']));

        @unlink($path);
    }

    public function testZeroPlaytimeWithValidBaselineProducesNoFalseErrors(): void
    {
        $path = self::tempFile('state-zero');
        $snapshots = new SteamSnapshots(new StateStore($path));
        $snapshots->record(new \DateTimeImmutable('2026-09-26T23:10:00Z'), ['427520' => [600, 'Factorio']]);

        $http = self::fakeHttp([
            'GetOwnedGames' => ['response' => ['games' => [
                ['appid' => 427520, 'name' => 'Factorio', 'playtime_forever' => 600],
                ['appid' => 730, 'name' => 'Free Claimed Game', 'playtime_forever' => 0],
            ]]],
        ]);
        $source = new SteamSource($http, 'key', '7656', $snapshots, static fn() => new \DateTimeImmutable('2026-09-27T23:30:00Z'));
        $report = self::settle($source->collect(new Window(new \DateTimeImmutable('2026-09-27T00:00:00Z'), new \DateTimeImmutable('2026-09-27T23:30:00Z'))));

        $this->assertTrue($report->isEmpty());
        $this->assertSame([], $report->errors);
        @unlink($path);
    }
}
