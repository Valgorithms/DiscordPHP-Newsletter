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

use Newsletter\Sources\GitHubSource;
use Newsletter\Window;

final class GitHubSourceTest extends TestCase
{
    private function window(): Window
    {
        return new Window(new \DateTimeImmutable('2026-09-27T00:00:00Z'), new \DateTimeImmutable('2026-09-28T00:00:00Z'));
    }

    /** @return list<array<string, mixed>> newest first, like the API */
    private function events(): array
    {
        return [
            ['type' => 'PullRequestEvent', 'public' => true, 'created_at' => '2026-09-27T18:00:00Z', 'repo' => ['name' => 'discord-php/DiscordPHP'],
                'payload' => ['action' => 'closed', 'number' => 1400, 'pull_request' => ['number' => 1400, 'title' => 'Add polls', 'merged' => true]]],
            ['type' => 'PushEvent', 'public' => false, 'created_at' => '2026-09-27T17:00:00Z', 'repo' => ['name' => 'me/secret'],
                'payload' => ['ref' => 'refs/heads/main', 'size' => 1, 'commits' => [['sha' => 'fff', 'message' => 'secret stuff']]]],
            ['type' => 'PushEvent', 'public' => true, 'created_at' => '2026-09-27T12:00:00Z', 'repo' => ['name' => 'discord-php/DiscordPHP'],
                'payload' => ['ref' => 'refs/heads/master', 'size' => 2, 'distinct_size' => 2, 'commits' => [
                    ['sha' => 'aaa', 'message' => "Fix cache\n\nlong body", 'distinct' => true],
                    ['sha' => 'bbb', 'message' => 'Add tests', 'distinct' => true],
                ]]],
            ['type' => 'IssueCommentEvent', 'public' => true, 'created_at' => '2026-09-27T10:00:00Z', 'repo' => ['name' => 'discord-php/DiscordPHP'],
                'payload' => ['issue' => ['number' => 12, 'title' => 'Crash on boot'], 'comment' => ['body' => 'Fixed in master']]],
            ['type' => 'WatchEvent', 'public' => true, 'created_at' => '2026-09-26T10:00:00Z', 'repo' => ['name' => 'yesterday/repo'], 'payload' => []],
        ];
    }

    public function testSummarisesPublicEventsInsideTheWindowOldestFirst(): void
    {
        $source = new GitHubSource(self::fakeHttp([]), 'valzargaming');
        $commits = [
            ['sha' => 'aaa', 'commit' => ['message' => 'Fix cache', 'author' => ['date' => '2026-09-27T11:59:00Z']], 'repository' => ['full_name' => 'discord-php/DiscordPHP', 'private' => false]],
            ['sha' => 'ccc', 'commit' => ['message' => 'Bump deps', 'author' => ['date' => '2026-09-27T09:00:00Z']], 'repository' => ['full_name' => 'Valgorithms/DiscordPHP-NHA', 'private' => false]],
        ];
        $report = $source->report($this->window(), $this->events(), $commits);

        $this->assertSame([
            '[discord-php/DiscordPHP] commented on issue #12 "Crash on boot": "Fixed in master"',
            '[discord-php/DiscordPHP] pushed 2 commits to master: Fix cache; Add tests',
            '[discord-php/DiscordPHP] merged pull request #1400 "Add polls"',
            '[Valgorithms/DiscordPHP-NHA] commits: Bump deps (ccc)',
        ], $report->highlights);
        $this->assertSame(3, $report->stats['commits']);
        $this->assertSame(1, $report->stats['pull_requests_merged']);
        $this->assertSame(2, $report->stats['repositories']);
        $this->assertStringNotContainsString('secret', $report->toPromptText());
    }

    public function testIncludesPrivateActivityOnlyWhenAskedTo(): void
    {
        $source = new GitHubSource(self::fakeHttp([]), 'valzargaming', 'token', includePrivate: true);

        $this->assertStringContainsString('me/secret', $source->report($this->window(), $this->events(), [])->toPromptText());
    }

    public function testCollectStopsPagingOnceEventsAreOlderThanTheWindow(): void
    {
        $http = self::fakeHttp(['/events' => $this->events(), '/search/commits' => ['items' => []]], $log);
        $report = self::settle(new GitHubSource($http, 'valzargaming', 'tkn')->collect($this->window()));

        $this->assertCount(1, array_filter($log, static fn($u) => str_contains($u, '/events')));
        $this->assertStringContainsString('author%3Avalzargaming', implode(' ', $log));
        $this->assertSame([], $report->errors);
        $this->assertNotEmpty($report->highlights);
    }

    public function testCurrentMergeStatusDoesNotRewriteEarlierCloseEvents(): void
    {
        $event = ['type' => 'PullRequestEvent', 'public' => true, 'created_at' => '2026-09-27T15:00:00Z', 'repo' => ['name' => 'example/repo'],
            'payload' => ['action' => 'closed', 'number' => 12, 'pull_request' => ['number' => 12]]];
        foreach (['2026-09-28T15:00:00Z' => 'closed', '2026-09-27T15:00:00Z' => 'merged'] as $mergedAt => $expected) {
            $http = self::fakeHttp(['/pulls/12' => ['number' => 12, 'title' => 'Fix cache', 'merged' => true, 'state' => 'closed', 'merged_at' => $mergedAt]]);
            $source = new GitHubSource($http, 'owner');
            $enriched = self::settle($source->enrich($this->window(), [$event]));
            $report = $source->report($this->window(), $enriched, []);
            self::assertStringContainsString($expected . ' pull request', $report->highlights[0]);
            self::assertSame($expected === 'merged' ? 1 : 0, $report->stats['pull_requests_merged'] ?? 0);
        }
    }

    public function testCollectFillsInWhatTrimmedEventPayloadsLeaveOut(): void
    {
        // The shapes the events feed serves now: no titles, no commit lists.
        $events = [
            ['type' => 'PullRequestReviewEvent', 'public' => true, 'created_at' => '2026-09-27T16:00:00Z', 'repo' => ['name' => 'discord-php/DiscordPHP'],
                'payload' => ['action' => 'created', 'review' => ['state' => 'changes_requested'], 'pull_request' => ['number' => 1414]]],
            ['type' => 'PullRequestEvent', 'public' => true, 'created_at' => '2026-09-27T15:00:00Z', 'repo' => ['name' => 'discord-php/DiscordPHP'],
                'payload' => ['action' => 'opened', 'number' => 1495, 'pull_request' => ['number' => 1495]]],
            ['type' => 'PushEvent', 'public' => true, 'created_at' => '2026-09-27T14:00:00Z', 'repo' => ['name' => 'Valgorithms/DiscordPHP-NHA'],
                'payload' => ['ref' => 'refs/heads/main', 'before' => 'aaa1111', 'head' => 'bbb2222']],
            ['type' => 'PushEvent', 'public' => true, 'created_at' => '2026-09-27T13:00:00Z', 'repo' => ['name' => 'discord-php/DiscordPHP.org'],
                'payload' => ['ref' => 'refs/heads/main', 'before' => '0000000000000000000000000000000000000000', 'head' => 'ccc3333']],
        ];
        $http = self::fakeHttp([
            '/pulls/1414' => ['number' => 1414, 'title' => 'Normalize options', 'merged' => false],
            '/pulls/1495' => ['number' => 1495, 'title' => 'Register the scheduled event exception handlers', 'merged' => false],
            // A branch that had master merged in: other people's and older commits, plus the merge itself.
            '/compare/aaa1111...bbb2222' => ['total_commits' => 5, 'commits' => [
                ['sha' => 'u1', 'author' => ['login' => 'someone-else'], 'parents' => [[]], 'commit' => ['message' => 'Upstream work', 'author' => ['date' => '2026-09-27T10:00:00Z']]],
                ['sha' => 'o1', 'author' => ['login' => 'ValZarGaming'], 'parents' => [[]], 'commit' => ['message' => 'Last week', 'author' => ['date' => '2026-09-20T10:00:00Z']]],
                ['sha' => 'm1', 'author' => ['login' => 'valzargaming'], 'parents' => [[], []], 'commit' => ['message' => "Merge branch 'master'", 'author' => ['date' => '2026-09-27T13:00:00Z']]],
                ['sha' => 'd1', 'author' => ['login' => 'valzargaming'], 'parents' => [[]], 'commit' => ['message' => "Teach the planner to mine\n\nbody", 'author' => ['date' => '2026-09-27T13:10:00Z']]],
                ['sha' => 'd2', 'author' => ['login' => 'valzargaming'], 'parents' => [[]], 'commit' => ['message' => 'Fix the relay', 'author' => ['date' => '2026-09-27T13:20:00Z']]],
            ]],
            '/events' => $events,
            '/search/commits' => ['items' => []],
        ], $log);

        $report = self::settle(new GitHubSource($http, 'valzargaming')->collect($this->window()));

        $this->assertSame([
            '[discord-php/DiscordPHP.org] pushed to main',
            '[Valgorithms/DiscordPHP-NHA] pushed 2 commits to main: Teach the planner to mine; Fix the relay',
            '[discord-php/DiscordPHP] opened pull request #1495 "Register the scheduled event exception handlers"',
            '[discord-php/DiscordPHP] reviewed pull request #1414 "Normalize options" (changes requested)',
        ], $report->highlights);
        $this->assertSame(2, $report->stats['commits']);
        $this->assertEmpty(array_filter($log, static fn($u) => str_contains($u, '0000000')), 'a new-branch push has nothing to compare');
    }

    public function testLeavesOutTheCommitsThatPublishTheNewsletter(): void
    {
        $source = new GitHubSource(self::fakeHttp([]), 'valzargaming', publishTargets: [['repo' => 'discord-php/DiscordPHP.org', 'branch' => 'main']]);
        $events = [
            // Only the publisher's commit: no line at all.
            ['type' => 'PushEvent', 'public' => true, 'created_at' => '2026-09-27T20:00:00Z', 'repo' => ['name' => 'valzargaming/valgorithms.com'],
                'payload' => ['ref' => 'refs/heads/main', 'size' => 1, 'commits' => [['sha' => 'n1', 'message' => 'Newsletter: 2026-09-26 — Polls land']]]],
            // A push to a publish target whose commits are unknown: most likely the publisher, so left out.
            ['type' => 'PushEvent', 'public' => true, 'created_at' => '2026-09-27T19:00:00Z', 'repo' => ['name' => 'discord-php/DiscordPHP.org'],
                'payload' => ['ref' => 'refs/heads/main', 'before' => 'a', 'head' => 'b']],
            // Real work mixed with a publish commit: only the work is counted.
            ['type' => 'PushEvent', 'public' => true, 'created_at' => '2026-09-27T18:00:00Z', 'repo' => ['name' => 'discord-php/DiscordPHP.org'],
                'payload' => ['ref' => 'refs/heads/main', 'size' => 2, 'distinct_size' => 2, 'commits' => [
                    ['sha' => 'w1', 'message' => 'Add the newsletter page', 'distinct' => true],
                    ['sha' => 'n2', 'message' => 'Newsletter: 2026-09-25 — Caches', 'distinct' => true],
                ]]],
        ];
        $commits = [
            ['sha' => 'n3', 'commit' => ['message' => 'Newsletter: 2026-09-27 — Today', 'author' => ['date' => '2026-09-27T21:00:00Z']], 'repository' => ['full_name' => 'discord-php/DiscordPHP.org', 'private' => false]],
        ];

        $report = $source->report($this->window(), $events, $commits);

        $this->assertSame(['[discord-php/DiscordPHP.org] pushed 1 commit to main: Add the newsletter page'], $report->highlights);
        $this->assertSame(1, $report->stats['commits']);
        $this->assertStringNotContainsString('Newsletter:', $report->toPromptText());
    }

    public function testOfTheBotsOwnRepositoryKeepsOnlyCommitsThatChangeWhatItDoes(): void
    {
        $self = 'Valgorithms/DiscordPHP-Newsletter';
        $events = [
            ['type' => 'PushEvent', 'public' => true, 'created_at' => '2026-09-27T18:00:00Z', 'repo' => ['name' => $self],
                'payload' => ['ref' => 'refs/heads/main', 'size' => 4, 'commits' => [
                    ['sha' => 'f1', 'message' => 'Post approved editions to Telegram channels', 'distinct' => true],
                    ['sha' => 'r1', 'message' => "Document Reddit's bot-account requirement", 'distinct' => true],
                    ['sha' => 'c1', 'message' => 'Quote .env values containing spaces', 'distinct' => true],
                    ['sha' => 't1', 'message' => 'Cover the Telegram publisher', 'distinct' => true],
                ]]],
            ['type' => 'IssuesEvent', 'public' => true, 'created_at' => '2026-09-27T17:00:00Z', 'repo' => ['name' => $self],
                'payload' => ['action' => 'opened', 'issue' => ['number' => 3, 'title' => 'Typo in README']]],
            ['type' => 'ReleaseEvent', 'public' => true, 'created_at' => '2026-09-27T16:00:00Z', 'repo' => ['name' => $self],
                'payload' => ['action' => 'published', 'release' => ['name' => 'v1.1.0']]],
        ];
        $http = self::fakeHttp([
            '/commits/f1' => ['files' => [['filename' => 'src/Newsletter/TelegramPublisher.php'], ['filename' => 'README.md']]],
            '/commits/c1' => ['files' => [['filename' => 'env.example'], ['filename' => 'README.md']]],
            '/commits/t1' => ['files' => [['filename' => 'tests/TelegramPublisherTest.php']]],
            '/events' => $events,
            '/search/commits' => ['items' => [
                ['sha' => 'f2', 'commit' => ['message' => 'Read the earlier editions before writing', 'author' => ['date' => '2026-09-27T19:00:00Z']], 'repository' => ['full_name' => $self, 'private' => false]],
            ]],
            '/commits/f2' => ['files' => [['filename' => 'src/Newsletter/Writer.php']]],
        ], $log);

        $report = self::settle(new GitHubSource($http, 'valzargaming', selfRepo: $self)->collect($this->window()));

        $this->assertSame([
            "[{$self}, this newsletter's own bot] pushed 1 commit to main: Post approved editions to Telegram channels",
            "[{$self}, this newsletter's own bot] commits: Read the earlier editions before writing (f2)",
        ], $report->highlights);
        $this->assertSame(2, $report->stats['commits']);
        $this->assertEmpty(array_filter($log, static fn($u) => str_contains($u, '/commits/r1')), 'a routine message needs no lookup');
    }

    public function testTellsRoutineCommitsAndSourceFilesApart(): void
    {
        foreach (['docs: explain the window', 'chore(deps): bump guzzle', 'Merge branch main', 'Document the Reddit setup', 'Fix typos in the README', 'Apply php-cs-fixer', 'Update the tests', 'Add tests for the writer'] as $routine) {
            $this->assertTrue(GitHubSource::isRoutine($routine), $routine);
        }
        foreach (['feat: post to Telegram', 'Fix the relay', 'Skip the newsletter channel when recording'] as $work) {
            $this->assertFalse(GitHubSource::isRoutine($work), $work);
        }
        foreach (['src/Newsletter/Writer.php', 'bot.php', 'devvit/src/main.ts'] as $source) {
            $this->assertTrue(GitHubSource::isSourceFile($source), $source);
        }
        foreach (['tests/WriterTest.php', 'README.md', 'env.example', '.php-cs-fixer.dist.php', '.github/workflows/ci.yml', 'composer.lock', 'devvit/src/main.test.ts'] as $other) {
            $this->assertFalse(GitHubSource::isSourceFile($other), $other);
        }
    }

    public function testCollectReportsApiFailuresAsErrors(): void
    {
        $http = self::fakeHttp(['/events' => [401, '{"message":"Bad credentials"}'], '/search/commits' => ['items' => []]]);
        $report = self::settle(new GitHubSource($http, 'valzargaming', 'bad')->collect($this->window()));

        $this->assertStringContainsString('Bad credentials', $report->errors[0]);
    }

    public function testDescribesWhatEachPullRequestDoesFromItsDescriptionCommitsFilesAndIssues(): void
    {
        $events = [
            ['type' => 'PullRequestReviewEvent', 'public' => true, 'created_at' => '2026-09-27T16:00:00Z', 'repo' => ['name' => 'Civ13/Civ13'],
                'payload' => ['action' => 'created', 'review' => ['state' => 'approved'], 'pull_request' => ['number' => 7]]],
            ['type' => 'PullRequestEvent', 'public' => true, 'created_at' => '2026-09-27T15:00:00Z', 'repo' => ['name' => 'Civ13/Civ13'],
                'payload' => ['action' => 'closed', 'number' => 5, 'pull_request' => ['number' => 5, 'merged' => true]]],
            ['type' => 'PullRequestEvent', 'public' => false, 'created_at' => '2026-09-27T15:00:00Z', 'repo' => ['name' => 'me/secret'],
                'payload' => ['action' => 'opened', 'number' => 1, 'pull_request' => ['number' => 1]]],
            ['type' => 'PullRequestEvent', 'public' => true, 'created_at' => '2026-09-27T14:00:00Z', 'repo' => ['name' => 'Valgorithms/DiscordPHP-Newsletter'],
                'payload' => ['action' => 'opened', 'number' => 3, 'pull_request' => ['number' => 3]]],
        ];
        $body = "<!-- Describe your change -->\n## About The Pull Request\nCrops now wilt in winter unless they are in a greenhouse.\n\n"
            . "![screenshot](https://example.com/a.png)\n## Testing\n- [x] I tested this\n\nFixes #44 and closes Civ13/Civ13-wiki#2\n\n"
            . ":cl:\nadd: Greenhouses keep crops alive through winter.\nfix: Seeds no longer vanish when planted on snow.\n/:cl:";
        $http = self::fakeHttp([
            '/pulls/5/commits' => [
                ['commit' => ['message' => "Wilt crops in winter\n\nbody"], 'parents' => [[]]],
                ['commit' => ['message' => "Merge branch 'master' into winter"], 'parents' => [[], []]],
                ['commit' => ['message' => 'Keep greenhouse crops alive'], 'parents' => [[]]],
            ],
            '/pulls/5/files' => [['filename' => 'code/modules/farming/crops.dm'], ['filename' => 'code/modules/farming/greenhouse.dm'], ['filename' => 'html/changelog.html']],
            '/pulls/5' => ['number' => 5, 'title' => 'Seasonal crops', 'body' => $body, 'user' => ['login' => 'farmer'], 'labels' => [['name' => 'Feature'], ['name' => 'Balance']],
                'changed_files' => 3, 'additions' => 120, 'deletions' => 8, 'state' => 'closed', 'merged' => true],
            '/pulls/7' => ['number' => 7, 'title' => 'Faster boats', 'body' => 'Boats move twice as fast on rivers.', 'user' => ['login' => 'sailor']],
            '/issues/44' => ['number' => 44, 'title' => 'Crops grow in snow', 'body' => 'Wheat keeps growing in a blizzard.'],
            '/Civ13-wiki/issues/2' => ['number' => 2, 'title' => 'Document greenhouses', 'body' => ''],
            '/pulls/1' => ['number' => 1, 'title' => 'Secret', 'body' => 'secret plans'],
            '/pulls/3' => ['number' => 3, 'title' => 'Bot change', 'body' => 'bot internals'],
            '/events' => $events,
            '/search/commits' => ['items' => []],
        ], $log);

        $report = self::settle(new GitHubSource($http, 'valzargaming', selfRepo: 'Valgorithms/DiscordPHP-Newsletter')->collect($this->window()));

        $this->assertCount(2, $report->details);
        [$merged, $reviewed] = $report->details;
        $this->assertStringStartsWith('Civ13/Civ13#5 "Seasonal crops" (the owner merged it; author @farmer; labels: Feature, Balance; 3 files changed (+120/-8), mostly in code/modules/farming (2), html (1))', $merged);
        $this->assertStringContainsString('Description: Changelog: add: Greenhouses keep crops alive through winter. fix: Seeds no longer vanish', $merged);
        $this->assertStringContainsString('About The Pull Request: Crops now wilt in winter unless they are in a greenhouse.', $merged);
        $this->assertStringContainsString('Commits: Wilt crops in winter; Keep greenhouse crops alive', $merged);
        $this->assertStringContainsString('Closes issue #44 "Crops grow in snow": Wheat keeps growing in a blizzard.', $merged);
        $this->assertStringContainsString('Closes issue Civ13/Civ13-wiki#2 "Document greenhouses"', $merged);
        foreach (['Describe your change', 'screenshot', 'I tested this', 'Merge branch'] as $noise) {
            $this->assertStringNotContainsString($noise, $merged);
        }
        $this->assertStringStartsWith('Civ13/Civ13#7 "Faster boats" (the owner reviewed it; author @sailor)', $reviewed);
        $this->assertStringContainsString('Boats move twice as fast on rivers.', $reviewed);

        $prompt = $report->toPromptText();
        $this->assertStringContainsString('Change details', $prompt);
        $this->assertStringNotContainsString('secret plans', $prompt);
        $this->assertStringNotContainsString('bot internals', $prompt);
        $this->assertEmpty(array_filter($log, static fn($u) => str_contains($u, 'me/secret')), 'private repositories are never looked up');
    }

    public function testChangeDetailsSurviveFailedLookupsAndStayWithinTheRequestCap(): void
    {
        $events = [];
        for ($n = 101; $n <= 120; $n++) {
            $events[] = ['type' => 'PullRequestEvent', 'public' => true, 'created_at' => '2026-09-27T15:00:00Z', 'repo' => ['name' => 'discord-php/DiscordPHP'],
                'payload' => ['action' => 'opened', 'number' => $n, 'pull_request' => ['number' => $n, 'title' => "Change {$n}"]]];
        }
        $http = self::fakeHttp(['/pulls/102' => [500, '{"message":"boom"}'], '/pulls/101' => ['number' => 101, 'title' => 'Change 101', 'body' => 'Fixes #9']], $log);

        $details = self::settle(new GitHubSource($http, 'valzargaming')->changeDetails($this->window(), $events));

        $this->assertLessThanOrEqual(40, count($log));
        $this->assertCount(1, $details, 'only the pull request whose lookup returned something gets a detail');
        $this->assertStringContainsString('discord-php/DiscordPHP#101 "Change 101"', $details[0]);
    }

    public function testCommitBodiesBecomeDetailsButRoutineCommitsDoNot(): void
    {
        $events = [
            ['type' => 'PushEvent', 'public' => true, 'created_at' => '2026-09-27T12:00:00Z', 'repo' => ['name' => 'discord-php/DiscordPHP'],
                'payload' => ['ref' => 'refs/heads/master', 'commits' => [
                    ['sha' => 'aaa1111', 'message' => "Fix voice reconnects\n\nThe bot now rejoins the channel after a gateway resume.", 'distinct' => true],
                    ['sha' => 'bbb2222', 'message' => "docs: explain voice\n\nLong docs.", 'distinct' => true],
                    ['sha' => 'ccc3333', 'message' => 'One-liner', 'distinct' => true],
                ]]],
        ];

        $report = new GitHubSource(self::fakeHttp([]), 'valzargaming')->report($this->window(), $events, []);

        $this->assertSame(['[discord-php/DiscordPHP] commit aaa1111 "Fix voice reconnects": The bot now rejoins the channel after a gateway resume.'], $report->details);
    }

    public function testFindsTheIssuesAPullRequestCloses(): void
    {
        $this->assertSame(
            [['me/repo', 12], ['other/repo', 3], ['me/repo', 40]],
            GitHubSource::linkedIssues("Fixes #12, resolves other/repo#3.\nCloses https://github.com/me/repo/issues/40\nSee #99", 'me/repo'),
        );
    }

    public function testFiltersNoiseDeduplicatesShasCachesPullLookupsAndStripsControlBytes(): void
    {
        $events = [
            // PR title enrichment must win priority even when 45 push events come first.
            ...array_map(static fn(int $i): array => [
                'type' => 'PushEvent',
                'public' => true,
                'created_at' => '2026-09-27T19:00:00Z',
                'repo' => ['name' => 'Civ13/Civ13'],
                'payload' => ['ref' => "refs/heads/branch-{$i}", 'before' => "b{$i}", 'head' => "h{$i}"],
            ], range(1, 45)),
            ['type' => 'PullRequestEvent', 'public' => true, 'created_at' => '2026-09-27T18:30:00Z', 'repo' => ['name' => 'Civ13/Civ13'],
                'payload' => ['action' => 'closed', 'number' => 99, 'pull_request' => ['number' => 99, 'merged' => true]]],
            // Metadata noise that should never reach highlights:
            ['type' => 'PullRequestEvent', 'public' => true, 'created_at' => '2026-09-27T18:20:00Z', 'repo' => ['name' => 'Civ13/Civ13'],
                'payload' => ['action' => 'assigned', 'number' => 99, 'pull_request' => ['number' => 99, 'title' => 'Naval fix']]],
            ['type' => 'IssuesEvent', 'public' => true, 'created_at' => '2026-09-27T18:15:00Z', 'repo' => ['name' => 'Civ13/Civ13'],
                'payload' => ['action' => 'labeled', 'issue' => ['number' => 10, 'title' => 'Bug']]],
            ['type' => 'CreateEvent', 'public' => true, 'created_at' => '2026-09-27T18:10:00Z', 'repo' => ['name' => 'Civ13/Civ13'],
                'payload' => ['ref_type' => 'branch', 'ref' => 'claude/temp-work']],
            ['type' => 'DeleteEvent', 'public' => true, 'created_at' => '2026-09-27T18:11:00Z', 'repo' => ['name' => 'Civ13/Civ13'],
                'payload' => ['ref_type' => 'branch', 'ref' => 'claude/temp-work']],
            ['type' => 'CreateEvent', 'public' => true, 'created_at' => '2026-09-27T18:12:00Z', 'repo' => ['name' => 'Civ13/Civ13'],
                'payload' => ['ref_type' => 'tag', 'ref' => 'v2.0.0']],
            ['type' => 'IssueCommentEvent', 'public' => true, 'created_at' => '2026-09-27T18:05:00Z', 'repo' => ['name' => 'Civ13/Civ13'],
                'payload' => ['issue' => ['number' => 99, 'pull_request' => []], 'comment' => ['body' => '<!-- offline-ci-report v1 --> Offline CI passed']]],
            // Same commit pushed to feature branch and fast-forwarded to master: counted once, detailed once.
            ['type' => 'PushEvent', 'public' => true, 'created_at' => '2026-09-27T17:30:00Z', 'repo' => ['name' => 'Civ13/Civ13'],
                'payload' => ['ref' => 'refs/heads/master', 'commits' => [
                    ['sha' => 'dup1234', 'message' => "Fix autoassembler\n\nDetailed body with \x07autoassembler.dm and \x00null byte.", 'distinct' => true],
                ]]],
            ['type' => 'PushEvent', 'public' => true, 'created_at' => '2026-09-27T17:00:00Z', 'repo' => ['name' => 'Civ13/Civ13'],
                'payload' => ['ref' => 'refs/heads/feat/assembler', 'commits' => [
                    ['sha' => 'dup1234', 'message' => "Fix autoassembler\n\nDetailed body with \x07autoassembler.dm and \x00null byte.", 'distinct' => true],
                ]]],
        ];

        $http = self::fakeHttp([
            '/pulls/99/commits' => [],
            '/pulls/99/files' => [['filename' => 'code/naval.dm']],
            '/pulls/99' => ['number' => 99, 'title' => "Fix \x07propulsion", 'body' => "Stops \x00unpowered drift.", 'user' => ['login' => 'valzargaming']],
            '/compare/' => ['commits' => [
                // Merge commit only: compared push yields 0 own non-merge commits and must not spam "pushed to branch".
                ['sha' => 'm99', 'author' => ['login' => 'valzargaming'], 'parents' => [[], []], 'commit' => ['message' => 'Merge PR', 'author' => ['date' => '2026-09-27T18:59:00Z']]],
            ]],
            '/events' => $events,
            '/search/commits' => ['items' => []],
        ], $log);

        $report = self::settle(new GitHubSource($http, 'valzargaming')->collect($this->window()));

        $pullGets = array_filter($log, static fn(string $u): bool => str_ends_with($u, '/pulls/99'));
        $this->assertCount(1, $pullGets, 'enrich() and changeDetails() share one cached GET for /pulls/99');

        $this->assertSame([
            '[Civ13/Civ13] pushed 1 commit to feat/assembler: Fix autoassembler',
            '[Civ13/Civ13] created tag v2.0.0',
            '[Civ13/Civ13] merged pull request #99 "Fix propulsion"',
        ], $report->highlights);
        $this->assertSame(1, $report->stats['commits']);
        $this->assertCount(2, $report->details, 'one PR detail and one deduplicated commit detail');
        $prompt = $report->toPromptText();
        $this->assertStringNotContainsString("\x00", $prompt);
        $this->assertStringNotContainsString("\x07", $prompt);
        $this->assertStringContainsString('autoassembler.dm', $prompt);
    }
}
