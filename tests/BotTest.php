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

use Newsletter\Bot\ApprovalFlow;
use Newsletter\Bot\Renderer;
use Newsletter\Bot\Scheduler;
use Newsletter\Draft;
use Newsletter\StateStore;
use Newsletter\Window;
use Newsletter\Writer;

final class BotTest extends TestCase
{
    public function testCustomIdsRoundTrip(): void
    {
        $this->assertSame(['action' => 'approve', 'key' => '2026-09-27-2', 'revision' => 3], Renderer::parseCustomId('newsletter:approve:2026-09-27-2:3'));
        $this->assertNull(Renderer::parseCustomId('something:else'));
        $this->assertNull(Renderer::parseCustomId('newsletter:delete:2026-09-27:1'));
    }

    public function testBlocksAreTrimmedToTheTextBudget(): void
    {
        $draft = new Draft('Headline', 'Intro', [
            ['title' => 'Long', 'body' => str_repeat('a', 3000)],
            ['title' => 'Also long', 'body' => str_repeat('b', 2000)],
            ['title' => 'Short', 'body' => 'short'],
        ], 'Bye');

        $blocks = Renderer::blocks($draft, '-# footer', 1500);

        $this->assertLessThanOrEqual(1500, array_sum(array_map('mb_strlen', $blocks)));
        $this->assertStringContainsString('## Short', implode("\n", $blocks));
        $this->assertStringEndsWith('…', $blocks[1]);
    }

    public function testApprovalMessageCarriesTheButtonsForTheCurrentRevision(): void
    {
        $window = new Window(new \DateTimeImmutable('2026-09-27T00:00:00Z'), new \DateTimeImmutable('2026-09-27T23:30:00Z'));
        $edition = [
            'key' => '2026-09-27', 'revision' => 2, 'history' => [['instructions' => 'shorter']],
            'draft' => ['headline' => 'H', 'intro' => 'I', 'sections' => [['title' => 'T', 'body' => 'B']], 'signoff' => ''],
            'reports' => [['source' => 'steam', 'errors' => ['private profile']]],
        ];

        $json = json_encode(Renderer::approval($edition, $window, ['discord-php/DiscordPHP.org', 'valzargaming/valgorithms.com']), JSON_UNESCAPED_SLASHES);

        $this->assertStringContainsString('newsletter:approve:2026-09-27:2', $json);
        $this->assertStringContainsString('newsletter:edit:2026-09-27:2', $json);
        $this->assertStringContainsString('newsletter:reject:2026-09-27:2', $json);
        $this->assertStringContainsString('private profile', $json);
        $this->assertStringContainsString('shorter', $json);
        $this->assertStringContainsString('also publishes it to discord-php/DiscordPHP.org, valzargaming/valgorithms.com', $json);
    }

    public function testAShortNewsletterIsOneMessage(): void
    {
        $draft = new Draft('Headline', 'Intro', [['title' => 'T', 'body' => 'B']], 'Bye');
        $parts = Renderer::parts($draft, '-# Daily recap · Sunday');

        $this->assertSame([["# Headline\nIntro", "## T\nB", "Bye\n-# Daily recap · Sunday"]], $parts);
    }

    public function testTheDefaultLengthFillsAboutTwoParts(): void
    {
        // Prose like a real edition: short paragraphs with some **bold**, about 140 words per section.
        $paragraph = 'Snakes can be caught using a **snake hook**, and once captured, they can be fed to produce venom. Poison frogs can be kept in a **terrarium** and bred to generate more venom over time. ';
        $sections = [];
        for ($words = 0, $i = 1; $words < Writer::WORDS; $i++) {
            $body = trim(str_repeat($paragraph, 4));
            $sections[] = ['title' => "Section {$i}", 'body' => $body];
            $words += str_word_count(str_replace('**', '', $body));
        }

        $parts = Renderer::parts(new Draft('Venom arrives in Civ13', 'What is new for players.', $sections, 'Bye'), '-# Daily recap');

        $this->assertCount(2, $parts, 'Writer::WORDS should use the second part, not spill into a third');
        $this->assertSame([], array_filter($parts, static fn(array $p): bool => array_sum(array_map('mb_strlen', $p)) > Renderer::TEXT_BUDGET));
    }

    public function testALongNewsletterIsSplitIntoNumberedPartsInsteadOfTrimmed(): void
    {
        $sections = [];
        foreach (['Civ13', 'DiscordPHP', 'Bridge', 'Steam'] as $name) {
            $sections[] = ['title' => $name, 'body' => implode("\n\n", array_fill(0, 4, str_repeat("{$name} news. ", 40)))];
        }
        $draft = new Draft('Big week', 'Lots happened.', $sections, 'See you soon');

        $parts = Renderer::parts($draft, '-# Daily recap · Sunday');
        $text = implode("\n", array_merge(...$parts));

        $this->assertGreaterThan(1, count($parts));
        foreach ($parts as $i => $blocks) {
            $this->assertLessThanOrEqual(Renderer::TEXT_BUDGET, array_sum(array_map('mb_strlen', $blocks)));
            $this->assertStringEndsWith('Part ' . ($i + 1) . ' of ' . count($parts), end($blocks));
        }
        $this->assertStringStartsWith('# Big week', $parts[0][0]);
        $this->assertStringStartsWith('See you soon', end($parts[count($parts) - 1]));
        $this->assertStringNotContainsString('…', $text, 'nothing is trimmed when it fits in the parts');
        foreach ($sections as $section) {
            $this->assertSame(4, substr_count($text, str_repeat("{$section['title']} news. ", 40)));
        }
    }

    public function testAnOverlongSectionIsCutAtParagraphsAndTheTotalIsCapped(): void
    {
        $draft = new Draft('H', '', [['title' => 'Huge', 'body' => implode("\n\n", array_fill(0, 60, str_repeat('x', 900)))]], '');

        $parts = Renderer::parts($draft, '-# footer');

        $this->assertCount(Renderer::MAX_PARTS, $parts);
        foreach ($parts as $blocks) {
            $this->assertLessThanOrEqual(Renderer::TEXT_BUDGET, array_sum(array_map('mb_strlen', $blocks)));
        }
        $this->assertStringEndsWith('…', $parts[Renderer::MAX_PARTS - 1][count($parts[Renderer::MAX_PARTS - 1]) - 2]);
    }

    public function testAMultiPartApprovalShowsEveryPartWithTheButtonsUnderTheLast(): void
    {
        $window = new Window(new \DateTimeImmutable('2026-09-27T00:00:00Z'), new \DateTimeImmutable('2026-09-27T23:30:00Z'));
        $sections = array_map(static fn(int $i) => ['title' => "Section {$i}", 'body' => str_repeat("Words {$i}. ", 250)], range(1, 3));
        $edition = ['key' => '2026-09-27', 'revision' => 1, 'history' => [], 'reports' => [],
            'draft' => ['headline' => 'H', 'intro' => 'I', 'sections' => $sections, 'signoff' => 'Bye']];

        $messages = Renderer::approval($edition, $window);
        $json = array_map(static fn($m) => json_encode($m, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $messages);

        $this->assertGreaterThan(1, count($messages));
        $this->assertStringContainsString('posted in ', $json[0]);
        foreach ($json as $i => $message) {
            $this->assertSame($i === count($json) - 1, str_contains($message, 'newsletter:approve:2026-09-27:1'));
        }
        $this->assertCount(count(Renderer::newsletter(Draft::fromArray($edition['draft']), $window)), array_filter($json, static fn($m) => str_contains($m, 'Daily recap')));
    }

    public function testNextAndPreviousRunRespectTheTimeZone(): void
    {
        $tz = new \DateTimeZone('America/New_York');
        $now = new \DateTimeImmutable('2026-09-27T12:00:00-04:00');

        $this->assertSame('2026-09-27 23:30', Scheduler::nextRun($now, '23:30', $tz)->format('Y-m-d H:i'));
        $this->assertSame('2026-09-26 23:30', Scheduler::previousRun($now, '23:30', $tz)->format('Y-m-d H:i'));
        $this->assertSame('2026-09-28 08:00', Scheduler::nextRun($now, '08:00', $tz)->format('Y-m-d H:i'));
    }

    public function testStateStorePersistsEditionsAndHandsOutFreeKeys(): void
    {
        $path = self::tempFile('state');
        $state = new StateStore($path);
        $state->putEdition(['key' => '2026-09-27', 'status' => StateStore::STATUS_PENDING, 'created_at' => '2026-09-27T23:30:00+00:00', 'dm_message_ids' => ['111']]);
        $state->putEdition(['key' => '2026-09-26', 'status' => StateStore::STATUS_POSTED, 'created_at' => '2026-09-26T23:30:00+00:00']);

        $reloaded = new StateStore($path);
        $this->assertSame('2026-09-27-2', $reloaded->freeEditionKey('2026-09-27'));
        $this->assertSame(['2026-09-27'], array_column($reloaded->pendingEditions(), 'key'));
        $this->assertSame('2026-09-27', $reloaded->editionByDmMessage('111')['key']);
        $this->assertNull($reloaded->editionByDmMessage('222'));
    }

    public function testStateStoreRemembersPublishedEditionsForTheWriter(): void
    {
        $path = self::tempFile('state');
        $state = new StateStore($path);
        $window = ['start' => '2026-09-25T00:00:00+00:00', 'end' => '2026-09-25T23:30:00+00:00'];
        $draft = ['headline' => 'Older', 'intro' => 'Before the archive existed.', 'sections' => [], 'signoff' => ''];
        // Posted before recordPublished() existed: still found through the editions.
        $state->putEdition(['key' => '2026-09-25', 'status' => StateStore::STATUS_POSTED, 'window' => $window, 'draft' => $draft, 'created_at' => '2026-09-25T23:30:00+00:00']);
        $state->putEdition(['key' => '2026-09-26', 'status' => StateStore::STATUS_REJECTED, 'window' => $window, 'draft' => $draft, 'created_at' => '2026-09-26T23:30:00+00:00']);
        $state->recordPublished(['key' => '2026-09-27', 'window' => ['start' => '2026-09-27T00:00:00+00:00', 'end' => '2026-09-27T23:30:00+00:00'],
            'draft' => ['headline' => 'Polls land', 'intro' => 'I merged polls.', 'sections' => [], 'signoff' => 'Bye'], 'posted_at' => '2026-09-27T23:40:00+00:00']);
        $state->pruneEditions(0); // pruning editions must not lose what was published

        $reloaded = new StateStore($path);
        $published = $reloaded->publishedEditions(5);
        $this->assertSame(['2026-09-27'], array_column($published, 'key'));
        $this->assertSame('Sunday, September 27, 2026', $published[0]['date']);
        $this->assertSame("# Polls land\n\nI merged polls.\n\n— Bye", $published[0]['markdown']);
        $this->assertSame([], $reloaded->publishedEditions(5, '2026-09-27'));
        $this->assertSame([], $reloaded->publishedEditions(0));

        $legacy = new StateStore(self::tempFile('state'));
        $legacy->putEdition(['key' => '2026-09-25', 'status' => StateStore::STATUS_POSTED, 'window' => $window, 'draft' => $draft, 'created_at' => '2026-09-25T23:30:00+00:00']);
        $this->assertSame(['Older'], array_column($legacy->publishedEditions(5), 'headline'));
    }

    public function testApprovalMessageWarnsWhenTheModelDidNotWriteTheDraft(): void
    {
        $window = new Window(new \DateTimeImmutable('2026-09-27T00:00:00Z'), new \DateTimeImmutable('2026-09-27T23:30:00Z'));
        $edition = [
            'key' => '2026-09-27', 'revision' => 1, 'history' => [], 'reports' => [],
            'fallback' => 'the model returned an empty reply',
            'draft' => ['headline' => 'H', 'intro' => 'I', 'sections' => [], 'signoff' => ''],
        ];

        $json = json_encode(Renderer::approval($edition, $window), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $this->assertStringContainsString("couldn't write this one", $json);
        $this->assertStringContainsString('the model returned an empty reply', $json);
        $this->assertStringContainsString('!rewrite', $json);
    }

    public function testFindsTheEditTextInsideALabelOrAnActionRow(): void
    {
        $input = (object) ['type' => 4, 'custom_id' => 'instructions', 'value' => 'Drop the Steam part'];
        $label = (object) ['type' => 18, 'component' => $input, 'components' => []];
        $row = (object) ['type' => 1, 'components' => [(object) ['type' => 4, 'custom_id' => 'instructions', 'value' => 'Shorter']]];

        $this->assertSame('Drop the Steam part', ApprovalFlow::submittedValue([$label], 'instructions'));
        $this->assertSame('Shorter', ApprovalFlow::submittedValue([$row], 'instructions'));
        $this->assertNull(ApprovalFlow::submittedValue([$label], 'something-else'));
    }
}
