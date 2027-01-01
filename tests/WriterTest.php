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
use Newsletter\Sources\SourceReport;
use Newsletter\Window;
use Newsletter\Writer;

final class WriterTest extends TestCase
{
    private const DRAFT = '{"headline":"Polls land in DiscordPHP","intro":"A productive Sunday.","sections":[{"title":"Code","body":"Merged discord-php/DiscordPHP#1400."}],"signoff":"See you tomorrow!"}';

    private function window(): Window
    {
        return new Window(new \DateTimeImmutable('2026-09-27T00:00:00Z'), new \DateTimeImmutable('2026-09-27T23:30:00Z'));
    }

    /** @return list<SourceReport> */
    private function reports(): array
    {
        return [
            new SourceReport('github', 'GitHub activity', ['[discord-php/DiscordPHP] merged pull request #1400 "Add polls"'], ['commits' => 3]),
            new SourceReport('steam', 'Steam activity'), // empty: no notes call
        ];
    }

    public function testBackgroundOnlyIsQuietAndNeverBecomesNewWork(): void
    {
        $context = new SourceReport('developer_context', 'Background', ['Bridge connects platforms.'], contextOnly: true);
        $writer = new Writer($this->fakeLlm([]), 'Valithor');
        $written = self::settle($writer->write($this->window(), [$context]));
        self::assertSame([], $this->prompts);
        self::assertSame([], $written['draft']->sections);
        self::assertStringNotContainsString('Bridge', $written['draft']->toMarkdown());
    }

    public function testBackgroundReachesComposeReviewAndSavedEvidenceWithoutANotesPass(): void
    {
        $context = new SourceReport('developer_context', 'Background', ['Bridge connects platforms.'], contextOnly: true);
        $writer = new Writer($this->fakeLlm(['notes', self::DRAFT, self::DRAFT]), 'Valithor');
        $reports = [...$this->reports(), $context];
        $written = self::settle($writer->write($this->window(), $reports));
        self::assertCount(3, $this->prompts);
        self::assertStringContainsString('BACKGROUND ONLY', $this->prompts[1]);
        self::assertStringContainsString('Bridge connects platforms.', $this->prompts[2]);
        self::assertArrayNotHasKey('developer_context', $written['notes']);
        $writer = new Writer($this->fakeLlm([self::DRAFT]), 'Valithor');
        self::settle($writer->revise($written['draft'], 'shorten', $written['notes'], [], $reports));
        self::assertStringContainsString('BACKGROUND ONLY', $this->prompts[3]);
    }

    public function testWriteRunsNotesComposeAndFactCheckInOrder(): void
    {
        $writer = new Writer($this->fakeLlm(['- Merged polls (#1400)', self::DRAFT, self::DRAFT]), 'Valithor');

        $written = self::settle($writer->write($this->window(), $this->reports()));

        $this->assertSame('Polls land in DiscordPHP', $written['draft']->headline);
        $this->assertSame(['github' => '- Merged polls (#1400)'], $written['notes']);
        $this->assertCount(3, $this->prompts);
        $this->assertStringContainsString('merged pull request #1400', $this->prompts[0]);
        $this->assertStringContainsString('- Merged polls (#1400)', $this->prompts[1]);
        $this->assertStringContainsString('Check every claim', $this->prompts[2]);
    }

    public function testTheWrittenNewsletterCitesNoPullRequestNumbers(): void
    {
        $draft = "# Winter farming\nCrops now survive winter in greenhouses. These changes were implemented through pull requests Civ13/Civ13#8556 and Civ13/Civ13#8557.\n\n— Bye";
        $writer = new Writer($this->fakeLlm(['- greenhouses', $draft, $draft]), 'Valithor');

        $written = self::settle($writer->write($this->window(), $this->reports()));

        $this->assertSame('Crops now survive winter in greenhouses.', $written['draft']->intro);
        $this->assertStringContainsString('leave out pull request, issue and', $this->prompts[0]);
        $this->assertStringContainsString('any sentence that only says which pull requests carried the work', $this->prompts[2]);

        // Edits the owner asks for are theirs: a number they ask to add stays.
        $this->prompts = [];
        $asked = "# Winter farming\nCrops now survive winter (Civ13/Civ13#8556).";
        $revised = self::settle(new Writer($this->fakeLlm([$asked]), 'Valithor')->revise(Draft::fromMarkdown($draft), 'Cite Civ13/Civ13#8556', []));
        $this->assertStringContainsString('Civ13/Civ13#8556', $revised->intro);
        $this->assertStringContainsString('unless they ask for them', $this->prompts[0]);
    }

    public function testTheWrittenNewsletterSaysEachThingOnce(): void
    {
        $stock = 'This change is now fully integrated into the game and should be visible to all players.';
        $draft = "# Lamps and ladders\nKerosene lamps arrive in Civ13.\n\n## Lamps\nKerosene lamps burn fuel. {$stock}\n\n## Ladders\nDrop ladders deploy with a click. {$stock}\n\n## Power\nInverters link AC grids. {$stock}";
        $writer = new Writer($this->fakeLlm(['- lamps', $draft, $draft]), 'Valithor');

        $written = self::settle($writer->write($this->window(), $this->reports()));

        $this->assertSame(['Kerosene lamps burn fuel.', 'Drop ladders deploy with a click.', 'Inverters link AC grids.'], array_column($written['draft']->sections, 'body'));
        $this->assertStringContainsString('Remove a sentence that repeats the opening or another section', $this->prompts[2]);
        $this->assertStringContainsString('Do not', $this->prompts[1]);
        $this->assertStringContainsString('preview or summarize the sections', $this->prompts[1]);
    }

    public function testComposeRetriesOnceThenFallsBackToTheTemplate(): void
    {
        $writer = new Writer($this->fakeLlm(['notes', 'not json', 'still not json']), 'Valithor', factCheck: false);

        $draft = self::settle($writer->write($this->window(), $this->reports()))['draft'];

        $this->assertStringStartsWith("Valithor's daily recap", $draft->headline);
        $this->assertSame('GitHub activity', $draft->sections[0]['title']);
        $this->assertStringContainsString('not usable', $this->prompts[2]);
    }

    public function testUnreachableModelStillProducesADraft(): void
    {
        $down = new \RuntimeException('Connection refused');
        $writer = new Writer($this->fakeLlm([$down, $down, $down]), 'Valithor');

        $written = self::settle($writer->write($this->window(), $this->reports()));

        $this->assertStringContainsString('merged pull request #1400', $written['draft']->sections[0]['body']);
        $this->assertStringContainsString('### GitHub activity', $written['notes']['github'], 'raw facts stand in for notes');
    }

    public function testQuietDayNeedsNoModel(): void
    {
        $writer = new Writer($this->fakeLlm([]), 'Valithor');
        $draft = self::settle($writer->write($this->window(), [new SourceReport('github', 'GitHub')]))['draft'];

        $this->assertStringContainsString('quiet day', $draft->intro);
        $this->assertSame([], $this->prompts);
    }

    public function testFactCheckFailureFallsBackToOriginalSourcesAndWarnsTheOwner(): void
    {
        $invented = '{"headline":"Released version 99","intro":"I released version 99 with every API supported.","sections":[],"signoff":""}';
        foreach (['garbage', new \RuntimeException('private transport diagnostic')] as $failure) {
            $writer = new Writer($this->fakeLlm(['Invented notes', $invented, $failure]), 'Valithor');
            $written = self::settle($writer->write($this->window(), $this->reports()));
            $text = $written['draft']->toMarkdown();
            self::assertStringNotContainsString('version 99', $text);
            self::assertStringContainsString('merged pull request #1400', $text);
            self::assertStringContainsString('factual review could not be completed', $written['fallback']);
            self::assertStringNotContainsString('private transport diagnostic', $written['fallback']);
        }
    }

    public function testSupporterReviewFailureRejectsInsteadOfReturningUncheckedContent(): void
    {
        $writer = new Writer($this->fakeLlm([self::DRAFT, new \RuntimeException('Review unavailable')]), 'Valithor');
        $this->expectExceptionMessage('Review unavailable');
        self::settle($writer->supporterUpdate(Draft::fromLlmJson(self::DRAFT)));
    }

    public function testReviseSendsTheInstructionsAndCurrentDraft(): void
    {
        $revised = str_replace('A productive Sunday.', 'Short and sweet.', self::DRAFT);
        $writer = new Writer($this->fakeLlm([$revised]), 'Valithor');

        $draft = self::settle($writer->revise(Draft::fromLlmJson(self::DRAFT), 'Make the intro shorter', ['github' => '- polls']));

        $this->assertSame('Short and sweet.', $draft->intro);
        $this->assertStringContainsString('Make the intro shorter', $this->prompts[0]);
        $this->assertStringContainsString('A productive Sunday.', $this->prompts[0]);
        $this->assertStringContainsString('- polls', $this->prompts[0]);
    }

    public function testReadsTheEarlierEditionsBeforeWritingAndChecking(): void
    {
        $previous = [['key' => '2026-09-26', 'date' => 'Saturday, September 26, 2026', 'markdown' => "# Caches get smarter\nI started moving the parts into route namespaces.\n\n— Until tomorrow"]];
        $writer = new Writer($this->fakeLlm(['- Finished the namespace move', self::DRAFT, self::DRAFT]), 'Valithor');

        self::settle($writer->write($this->window(), $this->reports(), $previous));

        $this->assertStringNotContainsString('Earlier editions', $this->prompts[0], 'notes describe today only');
        foreach ([1, 2] as $i) {
            $this->assertStringContainsString('=== Published Saturday, September 26, 2026 ===', $this->prompts[$i]);
            $this->assertStringContainsString('Headline: Caches get smarter', $this->prompts[$i]);
            $this->assertStringNotContainsString('# Caches get smarter', $this->prompts[$i], 'their headings are demoted');
        }
        $this->assertStringContainsString('Do not reuse their headlines', $this->prompts[1]);
        $this->assertStringContainsString('Do not announce again', $this->prompts[1]);
        $this->assertStringContainsString('must not be presented as today', (string) preg_replace('/\s+/', ' ', $this->prompts[2]));

        $this->prompts = [];
        self::settle(new Writer($this->fakeLlm(['notes', self::DRAFT]), 'Valithor', factCheck: false)->write($this->window(), $this->reports()));
        $this->assertStringNotContainsString('Earlier editions', $this->prompts[1], 'nothing to say before the first edition');

        $this->prompts = [];
        self::settle(new Writer($this->fakeLlm([self::DRAFT]), 'Valithor')->revise(Draft::fromLlmJson(self::DRAFT), 'Shorter', [], $previous));
        $this->assertStringContainsString('Caches get smarter', $this->prompts[0]);
    }

    public function testNeverReportsTheNewsletterItselfAsWork(): void
    {
        $writer = new Writer($this->fakeLlm(['notes', self::DRAFT, self::DRAFT]), 'Valithor');

        self::settle($writer->write($this->window(), $this->reports()));

        $this->assertStringContainsString('the newsletter itself being written, posted or published is not work', $this->prompts[0]);
        $this->assertStringContainsString("this newsletter's own bot", $this->prompts[0]);
        $this->assertStringContainsString('Remove any', $this->prompts[2]);
    }

    public function testReviseRejectsWhenTheModelNeverReturnsADraft(): void
    {
        $writer = new Writer($this->fakeLlm(['nope', 'nope']), 'Valithor');

        $this->expectException(\InvalidArgumentException::class);
        self::settle($writer->revise(Draft::fromLlmJson(self::DRAFT), 'x', []));
    }

    public function testWritesProseFromMarkdownAndSaysWhenItFellBack(): void
    {
        $prose = "# Polls land in DiscordPHP\nI merged the polls work today.\n\n— Cheers";
        $writer = new Writer($this->fakeLlm(['notes', $prose]), 'Valithor', factCheck: false);

        $written = self::settle($writer->write($this->window(), $this->reports()));

        $this->assertNull($written['fallback']);
        $this->assertSame('I merged the polls work today.', $written['draft']->intro);
        $this->assertStringContainsString('Reply with only the newsletter', $this->prompts[1]);

        $failing = new Writer($this->fakeLlm(['notes', new \RuntimeException('LLM server error: model requires more system memory'), 'x']), 'Valithor');
        $this->prompts = [];
        $fellBack = self::settle($failing->write($this->window(), $this->reports()));

        $this->assertSame('LLM server error: model requires more system memory', $fellBack['fallback']);
        $this->assertStringStartsWith("Valithor's daily recap", $fellBack['draft']->headline);
    }

    public function testFactCheckerUsesOriginalReportsInsteadOfInventedModelNotes(): void
    {
        $invented = 'Released version 99.0 with complete coverage of every API.';
        $writer = new Writer($this->fakeLlm([$invented, self::DRAFT, self::DRAFT]), 'Valithor');

        self::settle($writer->write($this->window(), $this->reports()));

        $this->assertStringContainsString($invented, $this->prompts[1], 'composition uses the derived notes');
        $this->assertStringContainsString('merged pull request #1400 "Add polls"', $this->prompts[2]);
        $this->assertStringNotContainsString($invented, $this->prompts[2], 'the checker must not accept notes as evidence');
        $this->assertStringContainsString('Original source evidence', $this->prompts[2]);
    }

    public function testFailedEmptySourcesDoNotBecomeAQuietDay(): void
    {
        $writer = new Writer($this->fakeLlm([]), 'Valithor');
        $reports = [SourceReport::failed('github', 'GitHub', 'connection refused'), new SourceReport('steam', 'Steam')];

        $written = self::settle($writer->write($this->window(), $reports));

        $this->assertSame([], $this->prompts, 'no model should invent activity when evidence is unavailable');
        $this->assertStringContainsString('incomplete', $written['draft']->headline);
        $this->assertStringContainsString('could not be read', $written['draft']->intro);
        $this->assertStringNotContainsString('quiet day', $written['draft']->intro);
        $this->assertStringNotContainsString('connection refused', $written['draft']->toMarkdown());
        $this->assertNull($written['fallback'], 'source failure is distinct from model failure');
        $this->assertStringContainsString('incomplete', Writer::fallback($this->window(), $reports, [], 'Valithor')->headline);
    }

    public function testPartialSourceFailuresReachCompositionAndReview(): void
    {
        $reports = [$this->reports()[0], SourceReport::failed('steam', 'Steam', 'private transport diagnostic')];
        $writer = new Writer($this->fakeLlm(['Merged polls', self::DRAFT, self::DRAFT]), 'Valithor');

        self::settle($writer->write($this->window(), $reports));

        $this->assertCount(3, $this->prompts, 'failed source has no notes call');
        $this->assertStringContainsString('Data coverage: steam reported incomplete data', $this->prompts[1]);
        $this->assertStringContainsString($this->window()->range(), $this->prompts[1]);
        $this->assertStringNotContainsString('private transport diagnostic', $this->prompts[1]);
        $this->assertStringContainsString('activity data unavailable', $this->prompts[2]);
        $fallback = Writer::fallback($this->window(), $reports, [], 'Valithor');
        $this->assertStringContainsString('Some sources could not be read', $fallback->intro);
        $this->assertStringNotContainsString('private transport diagnostic', $fallback->toMarkdown());
    }

    public function testRevisionUsesOriginalReportsAndRetainsOwnerInstructions(): void
    {
        $writer = new Writer($this->fakeLlm([self::DRAFT]), 'Valithor');

        self::settle($writer->revise(Draft::fromLlmJson(self::DRAFT), 'Add that I am on vacation.', ['github' => 'Invented version 99.0 release'], [], $this->reports()));

        $this->assertStringContainsString('merged pull request #1400 "Add polls"', $this->prompts[0]);
        $this->assertStringNotContainsString('Invented version 99.0 release', $this->prompts[0]);
        $this->assertStringContainsString('Add that I am on vacation.', $this->prompts[0]);
        $this->assertStringContainsString('use their wording', $this->prompts[0], 'owner-supplied facts remain trusted');
    }

    public function testLegacyReviewAndRevisionKeepSavedNotes(): void
    {
        $writer = new Writer($this->fakeLlm([self::DRAFT, self::DRAFT]), 'Valithor');
        $draft = Draft::fromLlmJson(self::DRAFT);
        self::settle($writer->review($draft, ['github' => 'Saved original notes']));
        self::settle($writer->revise($draft, 'Shorter', ['github' => 'Saved original notes']));

        foreach ($this->prompts as $prompt) {
            $this->assertStringContainsString('Original reports unavailable', $prompt);
            $this->assertStringContainsString('Saved original notes', $prompt);
        }
    }

    public function testEditorialGuidanceDistinguishesNewProgressAndActualOutcomes(): void
    {
        $previous = [['date' => 'Yesterday', 'markdown' => "# Introducing Frontier Systems\nI introduced the cooperative engineering project."]];
        $writer = new Writer($this->fakeLlm([self::DRAFT]), 'Valithor');
        self::settle($writer->compose($this->window(), $this->reports(), ['github' => 'An inventory fix is open for review.'], $previous));
        $system = $this->llmMessages[0][0]['content'];

        $this->assertStringContainsString('Lead with a concrete result', $system);
        $this->assertStringContainsString('Merge duplicate coverage', $system);
        $this->assertStringContainsString('merged code is not proof of deployment', $system);
        $this->assertStringContainsString('Never pad the draft', $system);
        $this->assertStringContainsString('Describe open work as intended behavior', $system);
        $this->assertStringContainsString('A previously introduced project is not a new announcement', $this->prompts[0]);
    }

    public function testNotesSeeTheChangeDetailsAndTheNewsletterSticksToLaymanFacts(): void
    {
        $reports = [new SourceReport(
            'github',
            'GitHub activity',
            ['[Civ13/Civ13] merged pull request #5 "Seasonal crops"'],
            details: ["Civ13/Civ13#5 \"Seasonal crops\" (the owner merged it)\n  Description: Crops now wilt in winter unless they are in a greenhouse."]
        )];
        $writer = new Writer($this->fakeLlm(['notes', self::DRAFT, self::DRAFT]), 'Valithor');

        self::settle($writer->write($this->window(), $reports));

        $this->assertStringContainsString('Crops now wilt in winter', $this->prompts[0]);
        $this->assertStringContainsString('plain layman terms', $this->prompts[0]);
        $this->assertStringContainsString('do NOT add "who notices"', $this->prompts[0]);
        $this->assertStringNotContainsString('DiscordPHP.org', $this->prompts[0], 'no fake project examples to hallucinate on quiet days');
        $this->assertStringContainsString('Crops now wilt in winter', $this->prompts[2], 'the fact-checker sees the same details');
        $system = $this->llmMessages[1][0]['content'];
        $this->assertStringContainsString('real newsletter', $system);
        $this->assertStringContainsString('Never just reword a title', $system);
        $this->assertStringContainsString('zero self-reinforcing or self-justifying statements', $system);
        $this->assertStringContainsString('These changes collectively contribute to a more robust and engaging ecosystem', $system);
        $this->assertStringContainsString('at most 6 sections', $this->prompts[1]);
    }

    public function testStripsSelfJustifyingBoilerplateAndSummarySectionsWhileKeepingLastRaw(): void
    {
        $rawDraft = <<<'MD'
            # Unpowered ships stay stationary in Civ13
            Unpowered hulls in Civ13 now halt instead of drifting at a fallback speed.

            ## Civ13 naval propulsion
            Ships without fuelled bolted engines, deployed sails, or manned oars now return a stationary delay instead of moving at 2.8 deciseconds per tile. These changes collectively contribute to a more robust and engaging ecosystem for both players and developers.

            ## Summary of Key Themes
            The recent updates to Civ13 reflect a commitment to enhancing both player experience and developer workflow.

            —
            The Valithor team
            MD;
        $writer = new Writer($this->fakeLlm(['- naval propulsion gating', $rawDraft, $rawDraft]), 'Valithor');

        $written = self::settle($writer->write($this->window(), $this->reports()));

        $this->assertNotNull($writer->lastRaw);
        $this->assertStringContainsString('collectively contribute', $writer->lastRaw->toMarkdown(), 'raw draft kept for honest grading');
        $this->assertCount(1, $written['draft']->sections, 'Summary of Key Themes section is removed');
        $this->assertStringNotContainsString('collectively contribute', $written['draft']->toMarkdown());
        $this->assertStringContainsString('2.8 deciseconds per tile', $written['draft']->sections[0]['body']);
        $this->assertSame('', $written['draft']->signoff);
    }

    public function testSteamPrecisionCaveatsDoNotTriggerFalseIncompleteCoverageWarnings(): void
    {
        $steamWithPrecisionNote = new SourceReport(
            'steam',
            'Steam activity',
            ['Played Factorio for about 1h 20m (12h lifetime)'],
            ['games_played' => 1],
            ['Playtime is an approximate snapshot difference; its baseline is 2026-09-26T23:50:00+00:00, not the exact window start.'],
        );
        $writer = new Writer($this->fakeLlm(['Played Factorio for about 1h 20m.', self::DRAFT, self::DRAFT]), 'Valithor');
        self::settle($writer->write($this->window(), [$steamWithPrecisionNote]));

        $this->assertStringContainsString('never treat personal gaming as software releases', $this->prompts[0]);
        $this->assertStringNotContainsString('reported incomplete data', $this->prompts[1]);

        $emptySteamWithCaveat = new SourceReport(
            'steam',
            'Steam activity',
            [],
            [],
            ['Playtime is an approximate snapshot difference; its baseline is 2026-09-26T23:50:00+00:00, not the exact window start.'],
        );
        $quiet = self::settle(new Writer($this->fakeLlm([]), 'Valithor')->write($this->window(), [$emptySteamWithCaveat]))['draft'];
        $this->assertStringContainsString('quiet day', $quiet->intro);
    }
}
