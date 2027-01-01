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

use Newsletter\Draft;
use Newsletter\Eval\EvalCase;
use Newsletter\Eval\Grader;
use Newsletter\Eval\Runner;
use Newsletter\Writer;

final class EvalTest extends TestCase
{
    private function case(string $id = 'lamps'): EvalCase
    {
        return EvalCase::fromArray(['id' => $id] + json_decode((string) file_get_contents(dirname(__DIR__) . '/eval/cases/civ13-lamps-nanoui.json'), true));
    }

    public function testEveryCommittedCaseLoads(): void
    {
        $files = glob(dirname(__DIR__) . '/eval/cases/*.json') ?: [];
        $this->assertGreaterThanOrEqual(6, count($files));
        $splits = [];
        foreach ($files as $file) {
            $case = EvalCase::fromArray(json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR));
            $this->assertNotSame('', $case->evidence());
            $splits[] = $case->split();
        }
        $this->assertContains('train', $splits);
        $this->assertContains('test', $splits);
    }

    public function testAGoodEditionPassesEveryCheck(): void
    {
        $draft = Draft::fromMarkdown("# Kerosene and gas lamps light Civ13's towns\nCiv13's 19th-century towns can now be lit with kerosene and gas lamps.\n\n## Lighting\nThe Factories research unlocks kerosene wall and table lamps, which burn kerosene from a refillable reservoir, and gas street lamps, which need a gas main.\n\n## Faster NanoUI\nNanoUI no longer pushes the full state when nothing changed: it compares an MD5 hash of the last update first.\n\n## Fire escapes, text review and power\nClicking the landing tile now lowers or raises a fire escape's drop ladder. Reviewers see every new or changed player-facing string. Phase 6 of the power grid adds rectifiers, inverters and HVDC converter stations that can join two AC grids that are not synchronised.\n\n— See you tomorrow");

        $graded = new Grader()->grade($this->case(), $draft, $draft, null, 1200);

        $this->assertSame(1.0, $graded['score'], json_encode($graded['checks']));
    }

    public function testTheKnownFailuresAreCaught(): void
    {
        $stock = 'This change is now fully integrated into the game and should be visible to all players.';
        $raw = Draft::fromMarkdown("# NanoUI Efficiency Boost and New Light Fixtures Now Live\nIt was a busy day. NanoUI now checks an MD5 hash before sending updates, cutting traffic by 40%.\n\n## NanoUI\nNanoUI now checks an MD5 hash before sending updates, cutting traffic by 40%. {$stock}\n\n## Lamps\nKerosene and gas lamps were added in Civ13/Civ13#8562. {$stock}\n\n## Ladders\nThe drop ladder deploys with a click. {$stock}");
        $final = $raw->withoutReferences()->withoutRepeats();

        $checks = new Grader()->grade($this->case(), $raw, $final, null, 1200)['checks'];

        $this->assertLessThan(1, $checks['duplication']['score'], 'repeated sentences and the stock line');
        $this->assertSame(0.0, $checks['references']['score']);
        $this->assertSame(0.0, $checks['unsupported_status']['score'], '"Now Live" with no release recorded');
        $this->assertStringContainsString('40%', $checks['numbers']['detail']);
        $this->assertSame(0.0, $checks['padding']['score'], 'busy day');
        $this->assertStringContainsString('Civ13', $checks['coverage']['detail']);
    }

    public function testStatusLinesRewordedEachTimeStillCountAsRepeats(): void
    {
        // From the first baseline run: every section closed with its status, in new words each time.
        $draft = Draft::fromMarkdown("# Civ13 lamps\nCiv13 gets kerosene lamps.\n\n## NanoUI\nNanoUI skips unchanged updates. The change has been merged and is live.\n\n## Lamps\nKerosene lamps come from the Factories research. The feature is fully implemented and available to all players.\n\n## Ladders\nClicking the landing tile lowers the ladder. The update is live and ready for use.\n\n## Text review\nReviewers see every changed string. The feature is fully implemented.");
        $checks = new Grader()->grade($this->case(), $draft, $draft, null, 1200)['checks'];

        $this->assertSame(round(1 - 3 / 9, 4), $checks['duplication']['score'], $checks['duplication']['detail']);

        $speculation = Draft::fromMarkdown("# Civ13 scarecrows\nCiv13 scarecrows now work on snow. Factorio got 2 hours of play; this suggests that players are still finding enjoyment in it, and it remains popular. No in-game changes were made.");
        $this->assertStringContainsString('speculation', new Grader()->grade($this->case(), $speculation, $speculation, null, 1200)['checks']['padding']['detail']);
        $this->assertStringNotContainsString('generic', new Grader()->grade($this->case(), $speculation, $speculation, null, 1200)['checks']['padding']['detail'], '"in-game changes" is not hype');
    }

    public function testInventedSectionsAreCaught(): void
    {
        // From round 1: a light day padded with projects the sources never mention.
        $case = EvalCase::fromArray(json_decode((string) file_get_contents(dirname(__DIR__) . '/eval/cases/light-day.json'), true));
        $draft = Draft::fromMarkdown("# Scarecrows protect winter crops in Civ13\nCiv13 scarecrows now work on snowy farmland.\n\n## Civ13: scarecrows in winter\nScarecrows ignored crows on snow-covered farmland tiles, so winter crops were eaten. They now work on snowy farmland too.\n\n## Valithor Bot: Enhancements for Community Interaction\nThe Valithor bot has undergone several enhancements aimed at improving community interaction and support.\n\n## Valithor Server Tools: Enhanced Monitoring and Analytics\nThe Valithor server tools have seen several enhancements aimed at improving monitoring and analytics capabilities.");

        $check = new Grader()->grade($case, $draft, $draft, null, 1200)['checks']['grounding'];

        $this->assertSame(round(1 - 2 / 3, 4), $check['score'], $check['detail']);
        $this->assertStringContainsString('Valithor Server Tools', $check['detail']);
    }

    public function testOpenWorkWrittenUpAsDoneIsCaught(): void
    {
        $case = EvalCase::fromArray(json_decode((string) file_get_contents(dirname(__DIR__) . '/eval/cases/open-work.json'), true));
        $done = Draft::fromMarkdown("# Inventory focus fixed\nI merged a change that keeps inventory focus after closing the crafting panel in FrontierSystems, and Civ13 ovens accept charcoal; DiscordPHP got a review.");
        $proposed = Draft::fromMarkdown("# Inventory focus proposal\nI opened a pull request that proposes keeping inventory focus after closing the crafting panel in FrontierSystems; Civ13 ovens now accept charcoal, and a DiscordPHP contribution got a review.");

        $grader = new Grader();
        // Two open pull requests: the owner's inventory change, and a contributor's soundboard change the owner reviewed.
        $this->assertSame(0.5, $grader->grade($case, $done, $done, null, 1200)['checks']['open_as_done']['score']);
        $reviewedAsDone = Draft::fromMarkdown("# Soundboard sounds\nI merged the guild soundboard sound repository for DiscordPHP, and Civ13 ovens accept charcoal.");
        $this->assertStringContainsString('soundboard', $grader->grade($case, $reviewedAsDone, $reviewedAsDone, null, 1200)['checks']['open_as_done']['detail']);
        $ensures = Draft::fromMarkdown("# Focus\nA recent update ensures that the inventory retains keyboard focus after the crafting panel is closed.");
        $this->assertSame(0.5, $grader->grade($case, $ensures, $ensures, null, 1200)['checks']['open_as_done']['score'], 'from round 1');
        $twice = Draft::fromMarkdown("# Ovens\nCiv13 ovens take charcoal.\n\n## Expanded Crafting Materials\nA recent update allows bakers' ovens to accept charcoal in addition to burning wood, giving players more fuel options.\n\n## Civ13: Expanded Crafting Materials\nThe update to bakers' ovens to accept charcoal in addition to wood gives players more fuel options for crafting.");
        $this->assertLessThan(1, $grader->grade($case, $twice, $twice, null, 1200)['checks']['duplication']['score'], 'the same change in two sections');
        $this->assertSame(1.0, $grader->grade($case, $proposed, $proposed, null, 1200)['checks']['open_as_done']['score']);
        $this->assertLessThan(1, $grader->grade($case, $reviewedAsDone, $reviewedAsDone, null, 1200)['checks']['open_as_done']['score'], 'the reviewed open pull request written up as merged fails');
    }

    public function testAReleaseRecordedMayBeCalledReleased(): void
    {
        $case = EvalCase::fromArray(json_decode((string) file_get_contents(dirname(__DIR__) . '/eval/cases/discordphp-release.json'), true));
        $draft = Draft::fromMarkdown("# DiscordPHP v10.72.1 ends the wmic warnings\nDiscordPHP v10.72.1 is released and live: Windows bots no longer print wmic warnings at startup.");

        $this->assertSame(1.0, new Grader()->grade($case, $draft, $draft, null, 1200)['checks']['unsupported_status']['score']);
    }

    public function testAReleaseOnlySupportsLiveClaimsAboutItsOwnProject(): void
    {
        $case = EvalCase::fromArray(json_decode((string) file_get_contents(dirname(__DIR__) . '/eval/cases/discordphp-release.json'), true));
        $reports = array_map(static fn($r) => $r->toArray(), $case->reports);
        $reports[0]['highlights'][] = '[Civ13/Civ13] merged pull request #8562 "Add kerosene and gas lamps"';
        $mixed = EvalCase::fromArray(['id' => 'mixed', 'window' => $case->window->toArray(), 'reports' => $reports]);
        $grader = new Grader();

        $civ13Live = Draft::fromMarkdown("# Two updates\nDiscordPHP v10.72.1 is out.\n\n## Civ13 lighting\nKerosene and gas lamps are now live for every player.");
        $discordLive = Draft::fromMarkdown("# DiscordPHP v10.72.1\nDiscordPHP v10.72.1 is now live.\n\n## Civ13 lighting\nKerosene and gas lamps were merged.");

        $this->assertSame(0.0, $grader->grade($mixed, $civ13Live, $civ13Live, null, 1200)['checks']['unsupported_status']['score']);
        $this->assertSame(1.0, $grader->grade($mixed, $discordLive, $discordLive, null, 1200)['checks']['unsupported_status']['score']);

        // Release evidence that names no project ("Release v2.0 is out") supports no claim.
        $unnamed = EvalCase::fromArray(['id' => 'unnamed', 'window' => $case->window->toArray(), 'reports' => [
            ['source' => 'github', 'title' => 'GitHub', 'highlights' => ['[Civ13/Civ13] merged pull request #8562 "Add kerosene and gas lamps"'], 'details' => ['Release v2.0 is out.']],
        ]]);
        $this->assertSame(0.0, $grader->grade($unnamed, $civ13Live, $civ13Live, null, 1200)['checks']['unsupported_status']['score']);
    }

    public function testAFallbackDraftScoresZero(): void
    {
        $draft = Draft::fromMarkdown("# x\ny");

        $this->assertSame(0.0, new Grader()->grade($this->case(), $draft, $draft, 'the model returned an empty reply', 1200)['score']);
    }

    public function testRunsEachCaseWithItsSeedAndScoresTheModelsOwnDraft(): void
    {
        $repeated = "# Lamps\nKerosene lamps arrive.\n\n## Lamps\nKerosene lamps burn kerosene. This change is now fully integrated into the game and should be visible to all players.\n\n## NanoUI\nNanoUI checks a hash. This change is now fully integrated into the game and should be visible to all players.\n\n## Ladders\nLadders deploy. This change is now fully integrated into the game and should be visible to all players.";
        $seeds = [];
        $runner = new Runner(function (int $seed) use (&$seeds, $repeated): Writer {
            $seeds[] = $seed;

            return new Writer($this->fakeLlm(['notes', $repeated, $repeated]), 'Valithor');
        }, new Grader(), 1200);

        $results = self::settle($runner->run([$this->case('a'), $this->case('b')], 2));

        $this->assertSame([1, 1, 2, 2], $seeds);
        $this->assertSame(['a#1', 'b#1', 'a#2', 'b#2'], array_map(static fn(array $r): string => "{$r['case']}#{$r['seed']}", $results));
        $this->assertSame($results[0]['draft'], Draft::fromArray($results[0]['draft_data'])->toMarkdown(), 'the structure is saved for regrading');
        $this->assertCount(4, $results);
        $this->assertLessThan(1, $results[0]['checks']['duplication']['score'], 'scored before the cleanup removed the repeats');
        $this->assertStringNotContainsString('fully integrated', $results[0]['draft']);
        $this->assertSame(4, Runner::summarize($results)['all']['n']);
    }

    public function testKeepsAChangeOnlyWhenTrainAndTestBothImprove(): void
    {
        $run = static fn(array $scores): array => array_map(static fn(string $key, float $score): array => ['case' => explode('#', $key)[0], 'seed' => (int) explode('#', $key)[1], 'split' => str_starts_with($key, 't-') ? 'test' : 'train', 'score' => $score], array_keys($scores), $scores);
        $baseline = $run(['a#1' => 0.5, 'b#1' => 0.6, 'c#1' => 0.55, 't-d#1' => 0.5, 't-e#1' => 0.6, 't-f#1' => 0.52]);

        $better = Runner::compare($baseline, $run(['a#1' => 0.7, 'b#1' => 0.8, 'c#1' => 0.74, 't-d#1' => 0.7, 't-e#1' => 0.79, 't-f#1' => 0.71]));
        $overfit = Runner::compare($baseline, $run(['a#1' => 0.7, 'b#1' => 0.8, 'c#1' => 0.74, 't-d#1' => 0.5, 't-e#1' => 0.6, 't-f#1' => 0.52]));
        $worse = Runner::compare($baseline, $run(['a#1' => 0.3, 'b#1' => 0.4, 'c#1' => 0.35, 't-d#1' => 0.5, 't-e#1' => 0.6, 't-f#1' => 0.52]));

        $this->assertSame('keep', $better['verdict']);
        $this->assertSame(['revert', 'train improved but test did not: likely overfitting'], [$overfit['verdict'], $overfit['reason']]);
        $this->assertSame('revert', $worse['verdict']);

        $missing = Runner::compare($baseline, array_slice($run(['a#1' => 0.9, 'b#1' => 0.9, 'c#1' => 0.9, 't-d#1' => 0.9, 't-e#1' => 0.9, 't-f#1' => 0.9]), 1));
        $this->assertSame('incomplete', $missing['verdict'], 'a case left out of the candidate');
        $one = static fn(array $scores): array => $run($scores);
        $single = Runner::compare($one(['a#1' => 0.5, 't-d#1' => 0.5]), $one(['a#1' => 0.51, 't-d#1' => 0.51]));
        $this->assertSame('insufficient', $single['verdict'], 'one pair per split has no measurable noise');
    }

    public function testTurnsStoredEditionsIntoCases(): void
    {
        $window = ['start' => '2026-12-12T18:00:00-05:00', 'end' => '2026-12-13T18:00:00-05:00'];
        $state = [
            'published' => [['key' => '2026-12-12', 'date' => 'Saturday', 'markdown' => '# Earlier', 'posted_at' => '2026-12-12T18:10:00-05:00']],
            'editions' => [
                '2026-12-13' => ['key' => '2026-12-13', 'status' => 'posted', 'window' => $window, 'created_at' => '2026-12-13T18:00:00-05:00',
                    'reports' => [['source' => 'github', 'title' => 'GitHub', 'highlights' => ['[Civ13/Civ13] merged pull request #1 "Lamps"']]],
                    'history' => [['at' => 'x', 'instructions' => 'Do not repeat the lamps in the opening']]],
                '2026-12-01' => ['key' => '2026-12-01', 'status' => 'posted', 'window' => $window], // no reports kept: skipped
                // Posted before the published archive existed: still earlier history for the 12-13 case.
                '2026-11-30' => ['key' => '2026-11-30', 'status' => 'posted', 'window' => $window, 'created_at' => '2026-11-30T18:00:00-05:00',
                    'draft' => ['headline' => 'Older edition', 'intro' => 'Before the archive.', 'sections' => [], 'signoff' => '']],
            ],
        ];

        $cases = EvalCase::fromState($state);

        $this->assertCount(1, $cases);
        $this->assertSame(['Do not repeat the lamps in the opening'], $cases[0]->feedback);
        $this->assertSame('# Earlier', $cases[0]->previous[0]['markdown']);
        $this->assertSame(['2026-12-12', '2026-11-30'], array_column($cases[0]->previous, 'key'), 'legacy posted editions count as earlier history too');
        $this->assertEquals($cases[0], EvalCase::fromArray($cases[0]->toArray()));
    }

    public function testSelfJustifyingBoilerplateSummarySectionsAndMissingDetailSpeculationArePenalized(): void
    {
        $grader = new Grader();
        $case = $this->case();

        $raw = Draft::fromMarkdown(<<<'MD'
            # Kerosene lamps light Civ13's towns
            Civ13's 19th-century towns can now be lit with kerosene and gas lamps.

            ## Lighting
            The Factories research unlocks kerosene wall and table lamps and gas street lamps. This change improves the overall player experience.

            ## UI rebuild
            NanoUI compares an MD5 hash of the last update first. While no specific details were provided, this likely includes extra fixes.

            ## Summary of Key Themes
            The recent updates reflect a commitment to quality. These changes collectively contribute to a more cohesive and engaging ecosystem for both players and developers.
            MD);
        $final = $raw->withoutReferences()->withoutRepeats()->withoutBoilerplate();

        $padding = $grader->grade($case, $raw, $final, null, 1200)['checks']['padding'];
        $this->assertSame(0.0, $padding['score']);
        $this->assertStringContainsString('self-justifying filler', $padding['detail']);
        $this->assertStringContainsString('summary section', $padding['detail']);
        $this->assertStringContainsString('speculation', $padding['detail']);
    }
}
