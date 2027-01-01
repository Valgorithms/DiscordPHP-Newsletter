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

final class DraftTest extends TestCase
{
    public function testSaysEachThingOnce(): void
    {
        // The 2026-12-13 edition, shortened: an opening that previews the sections, and a stock closing line.
        $draft = Draft::fromMarkdown(<<<'MD'
            # NanoUI Efficiency Boost and New Light Fixtures Now Live
            This edition focuses on improving the performance and usability of Civ13, with two major updates that directly affect how players interact with the game. The first is a significant efficiency improvement to the NanoUI system, which now avoids sending redundant refresh data to the client. This change reduces unnecessary data transfer and improves performance, especially for older clients. The second is the addition of new 19th-century light fixtures, including kerosene and gas lamps, which add historical variety to industrial and residential lighting.

            ## Improved UI Efficiency with NanoUI
            The NanoUI system has been optimized to avoid sending redundant refresh data to the client. It now checks for changes using an MD5 hash of the last update. This reduces unnecessary data transfer and improves performance, especially for older clients. This change is now fully integrated into the game and should be visible to all users who rely on the NanoUI.

            ## New Light Fixtures Added to the Game
            A new set of 19th-century light fixtures has been added to the game, including kerosene and gas lamps. Players can now build these historical lighting options in their cities, adding more variety to industrial and residential lighting. This addition is now fully integrated into the game and should be visible to all players who build lighting setups.

            ## Updated Fire Escape Mechanics
            Players can now click on the landing tile to deploy or retract the drop ladder. This update is now fully integrated into the game and should be visible to all players who use fire escapes.
            MD);

        $clean = $draft->withoutRepeats();

        $this->assertSame('This edition focuses on improving the performance and usability of Civ13, with two major updates that directly affect how players interact with the game.', $clean->intro);
        $this->assertSame('The NanoUI system has been optimized to avoid sending redundant refresh data to the client. It now checks for changes using an MD5 hash of the last update. This reduces unnecessary data transfer and improves performance, especially for older clients.', $clean->sections[0]['body']);
        $this->assertSame('A new set of 19th-century light fixtures has been added to the game, including kerosene and gas lamps. Players can now build these historical lighting options in their cities, adding more variety to industrial and residential lighting.', $clean->sections[1]['body']);
        $this->assertSame('Players can now click on the landing tile to deploy or retract the drop ladder.', $clean->sections[2]['body']);
        $this->assertStringNotContainsString('fully integrated', $clean->toMarkdown());
    }

    public function testKeepsSentencesThatShareWordsButNotFacts(): void
    {
        // From the review of #15: deploy and retract are two facts, however many words they share.
        $pair = new Draft('Ladders', 'Ladder controls changed.', [
            ['title' => 'Deploying', 'body' => 'Players can now click on the landing tile to deploy the ladder.'],
            ['title' => 'Retracting', 'body' => 'Players can now click on the landing tile to retract the ladder. The HUD button still works.'],
        ], '');
        $this->assertEquals($pair, $pair->withoutRepeats());

        // Three sentences opening alike but ending in different facts are not a stock line.
        $three = new Draft('Ladders', 'Ladder controls changed.', [
            ['title' => 'A', 'body' => 'Players can now click on the landing tile to deploy the ladder. Deploying is quick.'],
            ['title' => 'B', 'body' => 'Players can now click on the landing tile to retract the ladder. Retracting is quick.'],
            ['title' => 'C', 'body' => 'Players can now click on the landing tile to inspect the ladder. Inspecting is free.'],
        ], '');
        $this->assertEquals($three, $three->withoutRepeats());

        // A restriction in the opening is not a preview of a section that never states it.
        $restriction = new Draft('Ladders', 'Ladder controls changed. Players cannot retract the ladder during combat.', [
            ['title' => 'Ladders', 'body' => 'Players can deploy the ladder during combat. The HUD button still works.'],
        ], '');
        $this->assertEquals($restriction, $restriction->withoutRepeats());

        // From the second review: a qualifier, a status phrase leading into a fact, and two restrictions.
        $qualifier = new Draft('Ladders', 'Ladder controls changed.', [
            ['title' => 'Deploying', 'body' => 'Players can now click on the landing tile to deploy the ladder. It is quick.'],
            ['title' => 'Combat', 'body' => 'Players can now click on the landing tile to deploy the ladder during combat. The HUD button still works.'],
        ], '');
        $this->assertStringContainsString('during combat', $qualifier->withoutRepeats()->sections[1]['body'], 'the sentence with the qualifier stays');
        $this->assertStringNotContainsString('deploy the ladder.', $qualifier->withoutRepeats()->sections[0]['body'], 'the one that adds nothing goes');

        $statusLead = new Draft('Ladders', 'Ladder controls changed.', [
            ['title' => 'A', 'body' => 'The new controls are now available to all players to deploy ladders. Deploying is quick.'],
            ['title' => 'B', 'body' => 'The new controls are now available to all players to retract ladders. Retracting is quick.'],
            ['title' => 'C', 'body' => 'The new controls are now available to all players to inspect ladders. Inspecting is free.'],
        ], '');
        $this->assertEquals($statusLead, $statusLead->withoutRepeats());

        $conditions = new Draft('Controls', 'Controls changed.', [
            ['title' => 'A', 'body' => 'The new controls are now available to all players when climbing ladders. Climbing is quick.'],
            ['title' => 'B', 'body' => 'The new controls are now available to all players whenever crossing rooftops. Crossing is quick.'],
            ['title' => 'C', 'body' => 'The new controls are now available to all players using fire escapes. Escaping is free.'],
        ], '');
        $this->assertEquals($conditions, $conditions->withoutRepeats(), 'a condition after a status phrase is a fact');

        $notVsCan = new Draft('Ladders', 'Ladder controls changed. Players do not retract the ladder during combat.', [
            ['title' => 'Ladders', 'body' => 'Players can retract the ladder during combat. The HUD button still works.'],
        ], '');
        $this->assertEquals($notVsCan, $notVsCan->withoutRepeats(), '"do not" is a different fact from "can"');

        $twoRestrictions = new Draft('Ladders', 'Ladder controls changed. Players cannot retract the ladder during combat.', [
            ['title' => 'Ladders', 'body' => 'Players cannot deploy the ladder during combat. The HUD button still works.'],
        ], '');
        $this->assertEquals($twoRestrictions, $twoRestrictions->withoutRepeats());

        // A real copy still goes: the section's sentence says everything the opening's does.
        $copy = new Draft('NanoUI', 'NanoUI got faster. This change reduces unnecessary data transfer and improves performance, especially for older clients.', [
            ['title' => 'NanoUI', 'body' => 'It now checks an MD5 hash. This reduces unnecessary data transfer and improves performance, especially for older clients.'],
        ], '');
        $this->assertSame('NanoUI got faster.', $copy->withoutRepeats()->intro);
    }

    public function testKeepsWhatIsSaidOnlyOnce(): void
    {
        // A lead naming the main change, related sections that share words but not facts, a list, and a lone closing line.
        $draft = Draft::fromMarkdown(<<<'MD'
            # Kerosene lamps light Civ13's towns
            Kerosene and gas lamps now light Civ13's 19th-century towns. It was a week for builders.

            ## Lighting
            Kerosene and gas lamps are built from the Factories research tree and burn fuel to give light.
            - Gas lamps need a gas main.
            - Kerosene lamps need refilling.

            ## Power
            Rectifiers convert AC power to DC power for the grid. Inverters convert DC power back to AC power for the grid. This change is now fully integrated into the game and should be visible to all players.
            MD);

        $this->assertEquals($draft, $draft->withoutRepeats());

        $allPreview = new Draft('Lamps', 'Kerosene and gas lamps are built from the Factories research tree.', [['title' => 'Lighting', 'body' => 'Kerosene and gas lamps are built from the Factories research tree and burn fuel to give light.']], '');
        $this->assertSame('Kerosene and gas lamps are built from the Factories research tree.', $allPreview->withoutRepeats()->intro, 'the opening keeps a sentence');
    }

    public function testDropsPullRequestNumbersThatOnlyFillSpace(): void
    {
        $cases = [
            'Crops now survive winter in greenhouses. These changes were implemented through pull requests Civ13/Civ13#8556 and Civ13/Civ13#8557.' => 'Crops now survive winter in greenhouses.',
            'I fixed the crop bug (Civ13/Civ13#8556), so winter farms keep growing.' => 'I fixed the crop bug, so winter farms keep growing.',
            'The relay now reconnects on its own, merged in discord-php/DiscordPHP#1567.' => 'The relay now reconnects on its own.',
            'Players can now paint panels. See #8556 and #8557 for details.' => 'Players can now paint panels.',
            'The doorman wakes sleeping worlds again. This was PR #12.' => 'The doorman wakes sleeping worlds again.',
            'Saves are faster. Both fixes landed in pull request 8556 and pull request 8557.' => 'Saves are faster.',
            'Merged via Civ13/Civ13#8556: smoother train rides for everyone on the map.' => 'Smoother train rides for everyone on the map.',
            "- Fixed the doorman wakeup (Civ13/Civ13#8550)\n- Civ13/Civ13#8551\n- Faster saves" => "- Fixed the doorman wakeup\n- Faster saves",
            // Not references: left alone.
            'Our #1 priority stays the same, C# bots work, and 16x16 panels hang on walls.' => 'Our #1 priority stays the same, C# bots work, and 16x16 panels hang on walls.',
        ];
        foreach ($cases as $in => $out) {
            $draft = new Draft('Winter farming', 'An intro.', [['title' => 'Civ13', 'body' => $in]], 'Bye')->withoutReferences();
            $this->assertSame($out, $draft->sections[0]['body'], $in);
        }

        $onlyReferences = new Draft('Polls (discord-php/DiscordPHP#1400)', 'Polls landed. Implemented in discord-php/DiscordPHP#1400.', [['title' => 'Links', 'body' => 'discord-php/DiscordPHP#1400']], '');
        $clean = $onlyReferences->withoutReferences();
        $this->assertSame('Polls', $clean->headline);
        $this->assertSame('Polls landed.', $clean->intro);
        $this->assertSame([], $clean->sections, 'a section left with nothing is dropped');

        $nothingElse = new Draft('Headline', '', [['title' => 'Links', 'body' => 'See Civ13/Civ13#1.']], '');
        $this->assertSame($nothingElse, $nothingElse->withoutReferences(), 'a draft is never stripped down to nothing');
    }
    public function testParsesJsonWrappedInFencesAndChatter(): void
    {
        $draft = Draft::fromLlmJson("Sure! Here it is:\n```json\n{\"headline\":\"Shipped v10.20\",\"intro\":\"Big day.\",\"sections\":[{\"title\":\"Code\",\"body\":\"Merged two PRs.\"}],\"signoff\":\"Cheers\"}\n```");

        $this->assertSame('Shipped v10.20', $draft->headline);
        $this->assertSame([['title' => 'Code', 'body' => 'Merged two PRs.']], $draft->sections);
        $this->assertStringContainsString('## Code', $draft->toMarkdown());
    }

    public function testDefusesMassMentions(): void
    {
        $draft = Draft::fromArray(['headline' => 'Hi @everyone', 'intro' => '', 'sections' => [['title' => '', 'body' => 'ping @here']]]);

        $this->assertStringNotContainsString('@everyone', $draft->headline);
        $this->assertStringNotContainsString('@here', $draft->sections[0]['body']);
    }

    public function testRejectsDraftsWithoutAHeadlineOrContent(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Draft::fromArray(['headline' => 'Only a headline', 'intro' => '', 'sections' => []]);
    }

    public function testRejectsNonJson(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Draft::fromLlmJson('I could not write that.');
    }

    public function testCapsSectionCount(): void
    {
        $sections = array_fill(0, 12, ['title' => 'T', 'body' => 'B']);
        $this->assertCount(Draft::MAX_SECTIONS, Draft::fromArray(['headline' => 'H', 'sections' => $sections])->sections);
    }

    public function testParsesTheMarkdownTheWriterAsksFor(): void
    {
        $draft = Draft::fromLlmText(<<<'MD'
            Sure! Here's today's newsletter:

            # Three merges and a brand-new website
            Today was mostly about **DiscordPHP**: I spent the morning reviewing community pull requests.

            ## The website
            DiscordPHP.org went live.
            It maps every route.

            ## Gaming
            A quiet hour of Factorio.

            — See you tomorrow!
            MD);

        $this->assertSame('Three merges and a brand-new website', $draft->headline);
        $this->assertStringStartsWith('Today was mostly about **DiscordPHP**', $draft->intro);
        $this->assertSame(['The website', 'Gaming'], array_column($draft->sections, 'title'));
        $this->assertSame("DiscordPHP.org went live.\nIt maps every route.", $draft->sections[0]['body']);
        $this->assertSame('See you tomorrow!', $draft->signoff);
        $this->assertEquals($draft, Draft::fromMarkdown($draft->toMarkdown()), 'toMarkdown() round-trips');
    }

    public function testMarkdownWithoutAHeadingUsesTheFirstLine(): void
    {
        $draft = Draft::fromMarkdown("**A calm Sunday**\n\nI tidied up the docs and merged a small fix.");

        $this->assertSame('A calm Sunday', $draft->headline);
        $this->assertSame('I tidied up the docs and merged a small fix.', $draft->intro);
        $this->assertSame([], $draft->sections);
    }

    public function testMarkdownWithNothingButAHeadlineIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Draft::fromMarkdown('# Just a title');
    }

    public function testParsesFencedMarkdownMultilineSignoffCommitReferencesAndBoilerplate(): void
    {
        $reply = <<<'MD'
            Here is your factual newsletter draft:

            ```markdown
            # Unpowered ships halt in Civ13
            Unpowered ships no longer creep forward at a fallback speed (commit 9411699).

            ## Civ13 naval propulsion
            Ships now require a fuelled bolted engine, deployed sails, or manned oars before moving, and stay stationary when unpowered. Players who operate naval units will also benefit from these improvements.

            ## Civ13 UI bundle
            The `civ13-tgui.js` bundle was rebuilt. While the exact changes are not detailed, the update is expected to improve the overall user experience.

            ## Summary of Key Themes
            The recent updates reflect a commitment to enhancing player experience. These changes collectively contribute to a more robust and engaging ecosystem for both players and developers.

            —
            The Valithor team
            ```

            Let me know if you want another pass!
            MD;

        $parsed = Draft::fromLlmText($reply);
        $this->assertSame('Unpowered ships halt in Civ13', $parsed->headline);
        $this->assertSame('The Valithor team', $parsed->signoff);
        $this->assertStringNotContainsString('Let me know', $parsed->toMarkdown());

        $clean = $parsed->withoutReferences()->withoutRepeats()->withoutBoilerplate();
        $this->assertSame('Unpowered ships no longer creep forward at a fallback speed.', $clean->intro);
        $this->assertCount(2, $clean->sections, 'Summary of Key Themes section is dropped');
        $this->assertSame(
            'Ships now require a fuelled bolted engine, deployed sails, or manned oars before moving, and stay stationary when unpowered.',
            $clean->sections[0]['body'],
        );
        $this->assertSame('The `civ13-tgui.js` bundle was rebuilt.', $clean->sections[1]['body']);
        $this->assertSame('', $clean->signoff);

        // Hex-letter English words without digits must never be mistaken for commit hashes.
        $hexWord = new Draft('Facade repair', 'A commit defaced the stone facade.', [], 'See you tomorrow!');
        $this->assertSame('A commit defaced the stone facade.', $hexWord->withoutReferences()->intro);
        $this->assertSame('See you tomorrow!', $hexWord->withoutBoilerplate()->signoff);
    }
}
