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

namespace Newsletter\Sources;

use Newsletter\Http\JsonClient;
use Newsletter\SitePublisher;
use Newsletter\Window;
use React\Promise\PromiseInterface;

use function React\Promise\all;
use function React\Promise\resolve;

/**
 * The owner's GitHub activity: the user events feed (pushes, pull requests,
 * issues, reviews, comments, releases, …) plus a commit search, which still
 * carries commit messages when a push event's payload does not.
 *
 * Private-repository activity is dropped unless `$includePrivate` is set, so a
 * token with private scope cannot leak private repo names into a public post.
 *
 * Titles alone say little about what a change does, so the report also carries
 * change details ({@see changeDetails()}): for the window's pull requests, the
 * description (its changelog first), labels, author, the files it touches,
 * its commit messages and the issues it closes; and for pushed commits, the
 * body of their messages.
 *
 * The newsletter's own traces are not the owner's work, so they are left out:
 *  - the commits {@see SitePublisher} makes to publish an edition, and pushes
 *    to a publish target's branch whose commits are unknown;
 *  - everything in the newsletter bot's own repository (`$selfRepo`) except
 *    commits that change what the bot does: a commit is kept only when its
 *    message is not routine (docs, formatting, tests, merges…) and it changes
 *    a source file outside the tests ({@see functionalCommits()}).
 *
 * @link https://docs.github.com/en/rest/activity/events#list-events-for-the-authenticated-user
 * @link https://docs.github.com/en/rest/search/search#search-commits
 * @link https://docs.github.com/en/rest/commits/commits#get-a-commit
 * @link https://docs.github.com/en/rest/pulls/pulls#get-a-pull-request
 * @link https://docs.github.com/en/rest/pulls/pulls#list-commits-on-a-pull-request
 * @link https://docs.github.com/en/rest/pulls/pulls#list-pull-requests-files
 *
 * @since 1.0.0
 */
final class GitHubSource implements Source
{
    private const API = 'https://api.github.com';

    /** The events API serves at most 300 events (3 pages of 100). */
    private const MAX_EVENT_PAGES = 3;

    /** Cap on the extra requests {@see enrich()} makes for one window. */
    private const MAX_ENRICH_REQUESTS = 40;

    /** Cap on the commit lookups {@see functionalCommits()} makes for one window. */
    private const MAX_SELF_LOOKUPS = 20;

    /** Cap on the pull requests {@see changeDetails()} describes for one window. */
    private const MAX_DETAILED_PULLS = 10;

    /** Cap on the requests {@see changeDetails()} makes for one window. */
    private const MAX_DETAIL_REQUESTS = 40;

    /** Cap on the issues one pull request's details quote. */
    private const MAX_LINKED_ISSUES = 2;

    /** Cap on the commit-message details {@see report()} keeps for one window. */
    private const MAX_COMMIT_DETAILS = 10;

    /** A push that created its branch has no "before" commit to compare with. */
    private const NULL_SHA = '0000000000000000000000000000000000000000';

    /** Pull request event actions that represent real activity rather than metadata churn. */
    private const PR_ACTIONS = ['opened', 'reopened', 'closed', 'merged'];

    /** Issue event actions that represent real activity rather than label/assignee churn. */
    private const ISSUE_ACTIONS = ['opened', 'reopened', 'closed'];

    /** What `$selfRepo` lines are labelled with, so the writer knows what they are. */
    public const SELF_LABEL = "this newsletter's own bot";

    /**
     * Per-collection GET promise cache so {@see enrich()} and {@see changeDetails()}
     * never fetch the same pull request or issue URL twice in one window.
     *
     * @var array<string, PromiseInterface<array<mixed>>>
     */
    private array $getCache = [];

    /**
     * @param ?string                                   $selfRepo       `owner/repo` of the newsletter bot itself.
     * @param list<array{repo: string, branch: string}> $publishTargets Where {@see SitePublisher} commits editions.
     */
    public function __construct(
        private readonly JsonClient $http,
        private readonly string $username,
        private readonly ?string $token = null,
        private readonly bool $includePrivate = false,
        private readonly ?string $selfRepo = null,
        private readonly array $publishTargets = [],
    ) {}

    public function name(): string
    {
        return 'github';
    }

    public function collect(Window $window): PromiseInterface
    {
        $this->getCache = [];
        $errors = [];
        $events = $this->fetchEvents($window, 1, [])
            ->then(fn(array $events): PromiseInterface => $this->enrich($window, $events))
            ->then(null, function (\Throwable $e) use (&$errors): array {
                $errors[] = 'events: ' . $e->getMessage();

                return [];
            });
        $commits = $this->searchCommits($window)
            ->then(null, function (\Throwable $e) use (&$errors): array {
                $errors[] = 'commit search: ' . $e->getMessage();

                return [];
            });

        return all([$events, $commits])
            ->then(function (array $results) use ($window): PromiseInterface {
                [$events, $commits] = $results;

                return $this->functionalCommits($window, $events, $commits)
                    ->then(function (array $functional) use ($window, &$events, $commits): PromiseInterface {
                        return $this->changeDetailsWithEvents($window, $events)
                            ->then(static function (array $details) use (&$events, $commits, $functional): array {
                                return [$events, $commits, $functional, $details];
                            });
                    });
            })
            ->then(function (array $results) use ($window, &$errors): SourceReport {
                [$events, $commits, $functional, $details] = $results;

                return $this->report($window, $events, $commits, $errors, $functional, $details);
            })
            ->finally(function (): void {
                $this->getCache = [];
            });
    }

    /**
     * Builds the report from already-fetched API payloads. Public so it can be
     * tested without a transport.
     *
     * @param list<array<string, mixed>> $events     Raw `/users/{u}/events` items.
     * @param list<array<string, mixed>> $commits    Raw `/search/commits` items.
     * @param list<string>               $errors
     * @param array<string, true>        $functional Commits of `$selfRepo` that change what the bot does,
     *                                               by sha ({@see functionalCommits()}); its others are left out.
     * @param list<string>               $details    Pull request details from {@see changeDetails()}.
     */
    public function report(Window $window, array $events, array $commits, array $errors = [], array $functional = [], array $details = []): SourceReport
    {
        $highlights = [];
        $commitDetails = [];
        $stats = ['commits' => 0, 'pull_requests_opened' => 0, 'pull_requests_merged' => 0, 'issues_opened' => 0, 'issues_closed' => 0, 'reviews' => 0, 'comments' => 0];
        $repos = [];
        $seenShas = [];
        $keptShas = [];

        foreach (array_reverse($events) as $event) { // oldest first reads like a story
            if (! $this->keep($window, $event['created_at'] ?? null, (bool) ($event['public'] ?? true))) {
                continue;
            }
            $repo = (string) ($event['repo']['name'] ?? 'unknown repo');
            $type = (string) ($event['type'] ?? '');
            if ($type !== 'PushEvent' && $this->isSelf($repo)) {
                continue; // of the bot's own repository, only its functional changes are news
            }
            $payload = (array) ($event['payload'] ?? []);
            $line = null;

            switch ($type) {
                case 'PushEvent':
                    $branch = (string) preg_replace('#^refs/heads/#', '', (string) ($payload['ref'] ?? ''));
                    $listed = (array) ($payload['commits'] ?? []);
                    if ($listed === [] && ($this->isSelf($repo) || $this->isPublishTarget($repo, $branch))) {
                        break; // no way to tell the bot's own commits from real work; the commit search still finds the latter
                    }
                    if ($listed === [] && ($payload['compared'] ?? false) === true) {
                        break; // compare found zero non-merge commits by the owner inside this window
                    }
                    $pushed = [];
                    $skipped = 0;
                    foreach ($listed as $commit) {
                        $sha = (string) ($commit['sha'] ?? '');
                        $message = (string) ($commit['message'] ?? '');
                        if ($sha !== '' && isset($seenShas[$sha])) {
                            $skipped++;
                            continue; // already counted in an earlier push inside the same window
                        }
                        if ($sha !== '') {
                            $seenShas[$sha] = true;
                        }
                        if (! $this->isWork($repo, $sha, $message, $functional)) {
                            $skipped++;
                            continue;
                        }
                        if ($sha !== '') {
                            $keptShas[$sha] = true;
                        }
                        if (($commit['distinct'] ?? true) && isset($commit['message'])) {
                            $pushed[] = self::firstLine($message);
                            $this->commitDetail($commitDetails, $repo, $sha, $message);
                        }
                    }
                    $count = $skipped > 0 ? count($pushed) : (int) ($payload['distinct_size'] ?? $payload['size'] ?? count($pushed));
                    if ($count === 0 && ($skipped > 0 || ($payload['budget_skipped'] ?? false) === true || ! in_array($branch, ['main', 'master', 'trunk'], true))) {
                        break; // nothing new in it was the owner's work, or an uncompared feature-branch push
                    }
                    $stats['commits'] += $count;
                    $line = $count > 0
                        ? $this->label($repo) . " pushed {$count} commit" . ($count === 1 ? '' : 's') . " to {$branch}" . ($pushed ? ': ' . implode('; ', array_slice($pushed, 0, 8)) : '')
                        : "[{$repo}] pushed to {$branch}";
                    break;

                case 'PullRequestEvent':
                    $pr = (array) ($payload['pull_request'] ?? []);
                    $action = (string) ($payload['action'] ?? '');
                    if ($action === 'closed' && ($pr['merged'] ?? false)) {
                        $action = 'merged';
                    }
                    if (! in_array($action, self::PR_ACTIONS, true)) {
                        break;
                    }
                    if ($action === 'merged') {
                        $stats['pull_requests_merged']++;
                    } elseif ($action === 'opened') {
                        $stats['pull_requests_opened']++;
                    }
                    $line = "[{$repo}] {$action} pull request " . self::ref($payload['number'] ?? $pr['number'] ?? null, $pr['title'] ?? null);
                    break;

                case 'IssuesEvent':
                    $issue = (array) ($payload['issue'] ?? []);
                    $action = (string) ($payload['action'] ?? '');
                    if (! in_array($action, self::ISSUE_ACTIONS, true)) {
                        break;
                    }
                    if ($action === 'opened') {
                        $stats['issues_opened']++;
                    } elseif ($action === 'closed') {
                        $stats['issues_closed']++;
                    }
                    $line = "[{$repo}] {$action} issue " . self::ref($issue['number'] ?? null, $issue['title'] ?? null);
                    break;

                case 'IssueCommentEvent':
                    $rawComment = (string) ($payload['comment']['body'] ?? '');
                    if (str_contains($rawComment, '<!-- offline-ci-report')) {
                        break; // automated probe status comment posted under the owner's token
                    }
                    $issue = (array) ($payload['issue'] ?? []);
                    $stats['comments']++;
                    $kind = isset($issue['pull_request']) ? 'pull request' : 'issue';
                    $cleanedComment = isset($payload['comment']['body'])
                        ? self::clip((string) preg_replace('/<!--.*?(-->|$)/s', '', $rawComment), 160)
                        : '';
                    $line = "[{$repo}] commented on {$kind} " . self::ref($issue['number'] ?? null, $issue['title'] ?? null)
                        . ($cleanedComment !== '' ? ": \"{$cleanedComment}\"" : '');
                    break;

                case 'PullRequestReviewEvent':
                    $pr = (array) ($payload['pull_request'] ?? []);
                    $stats['reviews']++;
                    $state = strtolower(str_replace('_', ' ', (string) ($payload['review']['state'] ?? 'reviewed')));
                    $line = "[{$repo}] reviewed pull request " . self::ref($pr['number'] ?? null, $pr['title'] ?? null) . " ({$state})";
                    break;

                case 'PullRequestReviewCommentEvent':
                    $stats['comments']++;
                    break; // counted; one line per inline comment would drown the rest

                case 'CreateEvent':
                    $refType = (string) ($payload['ref_type'] ?? 'ref');
                    if ($refType === 'branch') {
                        break; // routine branch creation noise; commits and PRs carry the actual work
                    }
                    $line = $refType === 'repository'
                        ? "[{$repo}] created the repository"
                        : "[{$repo}] created {$refType} " . self::stripControlChars((string) ($payload['ref'] ?? ''));
                    break;

                case 'DeleteEvent':
                    $refType = (string) ($payload['ref_type'] ?? 'ref');
                    if ($refType === 'branch') {
                        break; // routine branch cleanup noise
                    }
                    $line = "[{$repo}] deleted {$refType} " . self::stripControlChars((string) ($payload['ref'] ?? ''));
                    break;

                case 'ReleaseEvent':
                    $release = (array) ($payload['release'] ?? []);
                    $line = "[{$repo}] " . ($payload['action'] ?? 'published') . ' release ' . self::stripControlChars((string) (($release['name'] ?? '') ?: ($release['tag_name'] ?? '')));
                    break;

                case 'ForkEvent':
                    $line = "forked {$repo}";
                    break;

                case 'WatchEvent':
                    $line = "starred {$repo}";
                    break;

                case 'PublicEvent':
                    $line = "[{$repo}] made the repository public";
                    break;

                case 'MemberEvent':
                    $line = "[{$repo}] " . ($payload['action'] ?? 'added') . ' collaborator ' . ($payload['member']['login'] ?? '');
                    break;

                case 'GollumEvent':
                    $line = "[{$repo}] edited the wiki";
                    break;
            }

            if ($line !== null) {
                $highlights[] = trim($line);
                $repos[$repo] = true;
            }
        }

        // Commits the search found that no push event already described.
        $extra = [];
        foreach ($commits as $item) {
            $sha = (string) ($item['sha'] ?? '');
            if ($sha === '' || isset($seenShas[$sha])) {
                continue;
            }
            if (! $this->keep($window, $item['commit']['author']['date'] ?? null, ! ($item['repository']['private'] ?? false))) {
                continue;
            }
            $repo = (string) ($item['repository']['full_name'] ?? 'unknown repo');
            $message = (string) ($item['commit']['message'] ?? '');
            $seenShas[$sha] = true;
            if (! $this->isWork($repo, $sha, $message, $functional)) {
                continue;
            }
            $extra[$repo][] = self::firstLine($message) . ' (' . substr($sha, 0, 7) . ')';
            $this->commitDetail($commitDetails, $repo, $sha, $message);
            $repos[$repo] = true;
        }
        foreach ($extra as $repo => $messages) {
            $highlights[] = $this->label($repo) . ' commits: ' . implode('; ', array_slice($messages, 0, 10)) . (count($messages) > 10 ? '; …' : '');
        }
        // A push whose payload carries no commit list still counted its size, and the
        // search may have found those same commits: take whichever count is larger.
        $stats['commits'] = max($stats['commits'], count($keptShas) + array_sum(array_map('count', $extra)));

        $stats = ['repositories' => count($repos)] + array_filter($stats);

        $details = array_merge($details, array_slice($commitDetails, 0, self::MAX_COMMIT_DETAILS));

        return new SourceReport('github', "GitHub activity (@{$this->username})", $highlights, $stats, $errors, false, $details);
    }

    /**
     * Adds a detail for a commit whose message explains more than its first
     * line does; routine commits and one-line messages add nothing.
     *
     * @param list<string> $details
     */
    private function commitDetail(array &$details, string $repo, string $sha, string $message): void
    {
        $parts = explode("\n", str_replace("\r\n", "\n", trim($message)), 2);
        $body = self::cleanText($parts[1] ?? '');
        if ($body === '' || self::isRoutine($message) || count($details) >= self::MAX_COMMIT_DETAILS) {
            return;
        }
        $details[] = "{$this->label($repo)} commit " . substr($sha, 0, 7) . ' "' . self::firstLine($message) . '": ' . self::clip($body, 400);
    }

    /**
     * Looks up what the window's pull requests are about, so the writer can
     * explain them rather than restate their titles: description, labels,
     * author, size and touched areas, commit messages, and the issues it
     * closes. Merged pull requests come first, then opened, closed and reviewed
     * ones; requests are capped, and a lookup that fails just leaves its part out.
     *
     * The status in a detail is what the owner did inside the window (from the
     * event), never the pull request's current state, which may be later news.
     *
     * @param list<array<string, mixed>> $events Raw (enriched) events.
     *
     * @return PromiseInterface<list<string>> One block per pull request.
     */
    public function changeDetails(Window $window, array $events): PromiseInterface
    {
        return $this->changeDetailsWithEvents($window, $events);
    }

    /**
     * @param list<array<string, mixed>> $events
     *
     * @return PromiseInterface<list<string>>
     */
    private function changeDetailsWithEvents(Window $window, array &$events): PromiseInterface
    {
        $rank = ['merged' => 0, 'opened' => 1, 'reopened' => 1, 'closed' => 2, 'reviewed' => 3];
        $pulls = []; // "repo#number" => [repo, number, action]
        $eventIndicesByPull = []; // "repo#number" => list<int>
        foreach ($events as $idx => $event) {
            $type = (string) ($event['type'] ?? '');
            $repo = (string) ($event['repo']['name'] ?? '');
            if (! in_array($type, ['PullRequestEvent', 'PullRequestReviewEvent'], true) || $repo === '' || $this->isSelf($repo)
                || ! $this->keep($window, $event['created_at'] ?? null, (bool) ($event['public'] ?? true))) {
                continue;
            }
            $payload = (array) ($event['payload'] ?? []);
            $number = $payload['pull_request']['number'] ?? $payload['number'] ?? null;
            if (! is_int($number) && ! (is_string($number) && ctype_digit($number))) {
                continue;
            }
            $action = $type === 'PullRequestReviewEvent' ? 'reviewed' : (string) ($payload['action'] ?? '');
            if ($action === 'closed' && ($payload['pull_request']['merged'] ?? false)) {
                $action = 'merged';
            }
            if (! isset($rank[$action])) {
                continue;
            }
            $key = "{$repo}#{$number}";
            $eventIndicesByPull[$key][] = $idx;
            if (! isset($pulls[$key]) || $rank[$action] < $rank[$pulls[$key][2]]) {
                $pulls[$key] = [$repo, (int) $number, $action];
            }
        }
        uasort($pulls, static fn(array $a, array $b): int => $rank[$a[2]] <=> $rank[$b[2]]);

        $budget = self::MAX_DETAIL_REQUESTS;
        $lookups = [];
        foreach (array_slice($pulls, 0, self::MAX_DETAILED_PULLS, true) as $key => [$repo, $number, $action]) {
            if ($budget < 3) {
                break;
            }
            $budget -= 3;
            $base = self::API . "/repos/{$repo}/pulls/{$number}";
            $lookups[] = all([
                $this->optional($base),
                $this->optional("{$base}/commits?per_page=50"),
                $this->optional("{$base}/files?per_page=100"),
            ])->then(function (array $bodies) use ($key, $repo, $number, $action, &$budget, &$events, $eventIndicesByPull): PromiseInterface {
                [$pull, $commits, $files] = $bodies;
                if (is_string($pull['title'] ?? null) && $pull['title'] !== '') {
                    foreach ($eventIndicesByPull[$key] ?? [] as $idx) {
                        if (! isset($events[$idx]['payload']['pull_request']['title'])) {
                            $events[$idx]['payload']['pull_request']['title'] = $pull['title'];
                        }
                    }
                }
                $issues = [];
                foreach (array_slice(self::linkedIssues((string) ($pull['body'] ?? ''), $repo), 0, self::MAX_LINKED_ISSUES) as [$issueRepo, $issue]) {
                    if ($budget < 1) {
                        break;
                    }
                    $budget--;
                    $issues[] = $this->optional(self::API . "/repos/{$issueRepo}/issues/{$issue}")
                        ->then(static fn(array $body): array => [$issueRepo, $issue, $body]);
                }

                return all($issues)->then(static fn(array $issues): string => self::pullDetail($repo, $number, $action, $pull, $commits, $files, $issues));
            });
        }

        return all($lookups)->then(static fn(array $details): array => array_values(array_filter($details, static fn(string $d): bool => $d !== '')));
    }

    /**
     * One pull request's detail block.
     *
     * @param array<mixed>                                    $pull    `/pulls/{n}` body.
     * @param array<mixed>                                    $commits `/pulls/{n}/commits` body.
     * @param array<mixed>                                    $files   `/pulls/{n}/files` body.
     * @param list<array{0: string, 1: int, 2: array<mixed>}> $issues  Linked issues: repo, number, `/issues/{n}` body.
     */
    public static function pullDetail(string $repo, int $number, string $action, array $pull, array $commits, array $files, array $issues = []): string
    {
        $title = is_string($pull['title'] ?? null) ? self::stripControlChars($pull['title']) : '';
        $facts = [$action === 'reviewed' ? 'the owner reviewed it' : "the owner {$action} it"];
        if (is_string($author = $pull['user']['login'] ?? null) && $author !== '') {
            $facts[] = "author @{$author}";
        }
        $labels = array_values(array_filter(array_map(static fn($l): string => is_array($l) ? self::stripControlChars((string) ($l['name'] ?? '')) : '', (array) ($pull['labels'] ?? []))));
        if ($labels !== []) {
            $facts[] = 'labels: ' . implode(', ', array_slice($labels, 0, 6));
        }
        $paths = array_values(array_filter(array_map(static fn($f): string => is_array($f) ? (string) ($f['filename'] ?? '') : '', $files)));
        $changed = (int) ($pull['changed_files'] ?? count($paths));
        if ($changed > 0) {
            $size = "{$changed} file" . ($changed === 1 ? '' : 's') . ' changed';
            if (isset($pull['additions'], $pull['deletions'])) {
                $size .= ' (+' . (int) $pull['additions'] . '/-' . (int) $pull['deletions'] . ')';
            }
            if ($areas = self::areas($paths)) {
                $size .= ", mostly in {$areas}";
            }
            $facts[] = $size;
        }

        $lines = ["{$repo}#{$number}" . ($title !== '' ? " \"{$title}\"" : '') . ' (' . implode('; ', $facts) . ')'];
        if (($description = self::describe((string) ($pull['body'] ?? ''))) !== '') {
            $lines[] = "  Description: {$description}";
        }
        $messages = [];
        foreach ($commits as $commit) {
            $message = is_array($commit) ? (string) ($commit['commit']['message'] ?? '') : '';
            if ($message === '' || count((array) ($commit['parents'] ?? [])) > 1 || preg_match('/^merge\b/i', $message)) {
                continue;
            }
            $first = self::firstLine($message);
            if ($first !== $title && ! in_array($first, $messages, true)) {
                $messages[] = $first;
            }
        }
        if ($messages !== []) {
            $lines[] = '  Commits: ' . implode('; ', array_slice($messages, 0, 8)) . (count($messages) > 8 ? '; …' : '');
        }
        foreach ($issues as [$issueRepo, $issue, $body]) {
            if (! is_string($body['title'] ?? null)) {
                continue;
            }
            $ref = $issueRepo === $repo ? "#{$issue}" : "{$issueRepo}#{$issue}";
            $issueTitle = self::stripControlChars($body['title']);
            $text = self::clip(self::cleanText((string) ($body['body'] ?? '')), 300);
            $lines[] = "  Closes issue {$ref} \"{$issueTitle}\"" . ($text !== '' ? ": {$text}" : '');
        }

        return count($lines) === 1 && $title === '' ? '' : implode("\n", $lines);
    }

    /**
     * What a pull request description says, without its template noise:
     * comments, images, checklists and badges go; a changelog block
     * (`:cl:` … `/:cl:`, as SS13 codebases write them) comes first.
     */
    public static function describe(string $body): string
    {
        $changelog = '';
        if (preg_match('#:cl:(.*?)(?:/:cl:|$)#s', $body, $m)) {
            $changelog = self::cleanText($m[1]);
            $body = str_replace($m[0], '', $body);
        }
        $text = self::cleanText($body);
        $text = ($changelog !== '' ? "Changelog: {$changelog}" . ($text !== '' ? ' | ' : '') : '') . $text;

        return self::clip($text, 700);
    }

    /** Markdown text flattened to one line, without template noise or ASCII control bytes. */
    private static function cleanText(string $text): string
    {
        $text = self::stripControlChars(str_replace("\r\n", "\n", $text), true);
        $text = (string) preg_replace([
            '/<!--.*?(-->|$)/s',                 // HTML comments (PR templates' instructions)
            '/!\[[^\]]*\]\([^)]*\)/',             // images
            '/<[^>]+>/',                         // HTML tags
            '/^\s*[-*]\s*\[[ xX]\].*$/m',          // checklists
            '/^.*(Generated (with|by) \[?Claude|claude-projects-attribution|Co-Authored-By:|claude\.ai\/code).*$/mi',
            '/\[([^\]]*)\]\([^)]*\)/',             // links keep their text
            '/\*\*|__/',                           // bold markers
            '/^\s*#{1,6}\s*(.+?)\s*#*\s*$/m',       // headings become labels
            '/^\s*[-*+]\s+/m',                   // list markers
        ], ['', '', '', '', '', '$1', '', '$1:', ''], $text);
        $lines = array_filter(array_map('trim', explode("\n", $text)), static fn(string $l): bool => $l !== '' && ! preg_match('/^[-=_*`]{3,}$/', $l));
        // A label with nothing under it ("## Testing:" followed by the next heading) says nothing.
        $lines = array_values($lines);
        $kept = [];
        foreach ($lines as $i => $line) {
            if (str_ends_with($line, ':') && (! isset($lines[$i + 1]) || str_ends_with($lines[$i + 1], ':'))) {
                continue;
            }
            $kept[] = $line;
        }

        return trim((string) preg_replace('/\s+/', ' ', implode(' ', $kept)));
    }

    /**
     * Issues a pull request description says it closes: `Fixes #12`,
     * `closes owner/repo#3`, or an issue URL after such a keyword.
     *
     * @return list<array{0: string, 1: int}> Repository and number.
     */
    public static function linkedIssues(string $body, string $repo): array
    {
        $found = [];
        preg_match_all('~\b(?:close[sd]?|fix(?:e[sd])?|resolve[sd]?)\b:?\s+(?:https://github\.com/([\w.-]+/[\w.-]+)/issues/|([\w.-]+/[\w.-]+)?#)(\d+)~i', $body, $matches, PREG_SET_ORDER);
        foreach ($matches as $m) {
            $target = ($m[1] ?? '') !== '' ? $m[1] : (($m[2] ?? '') !== '' ? $m[2] : $repo);
            $found["{$target}#{$m[3]}"] = [$target, (int) $m[3]];
        }

        return array_values($found);
    }

    /**
     * The directories most of a change touches, e.g. `code/modules/mob (4), html (1)`.
     *
     * @param list<string> $paths
     */
    private static function areas(array $paths): string
    {
        $counts = [];
        foreach ($paths as $path) {
            $segments = explode('/', $path);
            $dir = count($segments) > 1 ? implode('/', array_slice($segments, 0, min(3, count($segments) - 1))) : '(root)';
            $counts[$dir] = ($counts[$dir] ?? 0) + 1;
        }
        arsort($counts);

        return implode(', ', array_map(static fn(string $dir, int $n): string => "{$dir} ({$n})", array_keys(array_slice($counts, 0, 3, true)), array_slice($counts, 0, 3, true)));
    }

    /**
     * A cached GET whose failure is not fatal: resolves with an empty body instead.
     *
     * @return PromiseInterface<array<mixed>>
     */
    private function optional(string $url): PromiseInterface
    {
        return $this->cachedGet($url)->then(static fn($body): array => is_array($body) ? $body : [], static fn(): array => []);
    }

    /**
     * @return PromiseInterface<array<mixed>>
     */
    private function cachedGet(string $url): PromiseInterface
    {
        return $this->getCache[$url] ??= $this->http->get($url, $this->headers());
    }

    /**
     * Fills in what the events feed leaves out of its (now trimmed) payloads:
     * pull request and issue titles, and the commits of each push (via the
     * compare API, which also covers branches the commit search cannot see).
     * Pull request and issue titles are prioritized ahead of branch push compares
     * so bursts of branch pushes never starve pull request titles.
     *
     * @param list<array<string, mixed>> $events
     *
     * @return PromiseInterface<list<array<string, mixed>>>
     */
    public function enrich(Window $window, array $events): PromiseInterface
    {
        $titleLookups = []; // url => list of [event index, kind]
        $pushLookups = [];  // url => list of [event index, kind]
        foreach ($events as $i => $event) {
            if (! $this->keep($window, $event['created_at'] ?? null, (bool) ($event['public'] ?? true))) {
                continue;
            }
            $repo = (string) ($event['repo']['name'] ?? '');
            if ($repo === '') {
                continue;
            }
            $payload = (array) ($event['payload'] ?? []);

            switch ($event['type'] ?? '') {
                case 'PullRequestEvent':
                    $action = (string) ($payload['action'] ?? '');
                    if (! in_array($action, self::PR_ACTIONS, true) || $this->isSelf($repo)) {
                        break;
                    }
                    // no break
                case 'PullRequestReviewEvent':
                    if ($this->isSelf($repo)) {
                        break;
                    }
                    $number = $payload['pull_request']['number'] ?? $payload['number'] ?? null;
                    if ($number !== null && ! isset($payload['pull_request']['title'])) {
                        $titleLookups[self::API . "/repos/{$repo}/pulls/{$number}"][] = [$i, 'pull_request'];
                    }
                    break;

                case 'IssuesEvent':
                    $action = (string) ($payload['action'] ?? '');
                    if (! in_array($action, self::ISSUE_ACTIONS, true) || $this->isSelf($repo)) {
                        break;
                    }
                    $number = $payload['issue']['number'] ?? null;
                    if ($number !== null && ! isset($payload['issue']['title'])) {
                        $titleLookups[self::API . "/repos/{$repo}/issues/{$number}"][] = [$i, 'issue'];
                    }
                    break;

                case 'IssueCommentEvent':
                    if ($this->isSelf($repo) || str_contains((string) ($payload['comment']['body'] ?? ''), '<!-- offline-ci-report')) {
                        break;
                    }
                    $number = $payload['issue']['number'] ?? null;
                    if ($number !== null && ! isset($payload['issue']['title'])) {
                        $titleLookups[self::API . "/repos/{$repo}/issues/{$number}"][] = [$i, 'issue'];
                    }
                    break;

                case 'PushEvent':
                    $before = (string) ($payload['before'] ?? '');
                    $head = (string) ($payload['head'] ?? '');
                    if (empty($payload['commits']) && $head !== '' && $before !== '' && $before !== self::NULL_SHA) {
                        $pushLookups[self::API . "/repos/{$repo}/compare/{$before}...{$head}"][] = [$i, 'push'];
                    }
                    break;
            }
        }

        $lookups = $titleLookups + $pushLookups;
        foreach (array_slice($lookups, self::MAX_ENRICH_REQUESTS, null, true) as $targets) {
            foreach ($targets as [$i, $kind]) {
                if ($kind === 'push') {
                    $events[$i]['payload']['budget_skipped'] = true;
                }
            }
        }
        $requests = [];
        foreach (array_slice($lookups, 0, self::MAX_ENRICH_REQUESTS, true) as $url => $targets) {
            $requests[] = $this->cachedGet($url)->then(
                function (array $body) use (&$events, $targets, $window): void {
                    foreach ($targets as [$i, $kind]) {
                        if ($kind === 'push') {
                            $commits = $this->ownCommits($window, (array) ($body['commits'] ?? []));
                            $events[$i]['payload']['commits'] = $commits;
                            $events[$i]['payload']['size'] = count($commits);
                            $events[$i]['payload']['compared'] = true;
                        } else {
                            $existing = (array) ($events[$i]['payload'][$kind] ?? []);
                            $metadata = array_intersect_key($body, array_flip(['number', 'title', 'pull_request']));
                            // A current PR response cannot retroactively establish an event's status.
                            if ($kind === 'pull_request' && ($events[$i]['payload']['action'] ?? '') === 'closed'
                                && ! array_key_exists('merged', $existing) && is_string($body['merged_at'] ?? null)
                                && is_string($events[$i]['created_at'] ?? null)) {
                                try {
                                    if (new \DateTimeImmutable($body['merged_at']) == new \DateTimeImmutable($events[$i]['created_at'])) {
                                        $metadata['merged'] = true;
                                    }
                                } catch (\Throwable) {
                                }
                            }
                            $events[$i]['payload'][$kind] = $existing + $metadata;
                        }
                    }
                },
                static fn() => null,
            );
        }

        // $events is shared by reference with the callbacks above, so read it only once they have all run.
        return all($requests)->then(function () use (&$events): array {
            return $events;
        });
    }

    /**
     * The commits of a compared push that are really the owner's work from this
     * window. A push that merged `master` into a branch compares across every
     * upstream commit it pulled in (hundreds, by other people, from other days):
     * those, and merge commits themselves, are dropped.
     *
     * @param list<array<string, mixed>> $commits Raw compare-API commits.
     *
     * @return list<array{sha: string, message: string, distinct: bool}>
     */
    private function ownCommits(Window $window, array $commits): array
    {
        $own = [];
        foreach ($commits as $c) {
            $login = (string) ($c['author']['login'] ?? '');
            $date = $c['commit']['author']['date'] ?? null;
            if (strcasecmp($login, $this->username) !== 0
                || count((array) ($c['parents'] ?? [])) > 1
                || ! is_string($date)) {
                continue;
            }
            try {
                if (! $window->contains(new \DateTimeImmutable($date))) {
                    continue;
                }
            } catch (\Throwable) {
                continue;
            }
            $own[] = ['sha' => (string) ($c['sha'] ?? ''), 'message' => (string) ($c['commit']['message'] ?? ''), 'distinct' => true];
        }

        return $own;
    }

    /**
     * Which of the window's commits to the newsletter bot's own repository change
     * what it does: a message that is not routine, and a changed source file
     * outside the tests (a lookup per commit, which the events and search lack).
     * A commit whose lookup fails, or that is past the cap, is left out.
     *
     * @param list<array<string, mixed>> $events  Raw (enriched) events.
     * @param list<array<string, mixed>> $commits Raw `/search/commits` items.
     *
     * @return PromiseInterface<array<string, true>> By sha.
     */
    public function functionalCommits(Window $window, array $events, array $commits): PromiseInterface
    {
        if ($this->selfRepo === null) {
            return resolve([]);
        }

        $candidates = []; // sha => true
        foreach ($events as $event) {
            if (($event['type'] ?? '') !== 'PushEvent' || ! $this->isSelf((string) ($event['repo']['name'] ?? ''))
                || ! $this->keep($window, $event['created_at'] ?? null, (bool) ($event['public'] ?? true))) {
                continue;
            }
            foreach ((array) ($event['payload']['commits'] ?? []) as $commit) {
                if (isset($commit['sha']) && ! self::isRoutine((string) ($commit['message'] ?? ''))) {
                    $candidates[(string) $commit['sha']] = true;
                }
            }
        }
        foreach ($commits as $item) {
            if (isset($item['sha']) && $this->isSelf((string) ($item['repository']['full_name'] ?? ''))
                && $this->keep($window, $item['commit']['author']['date'] ?? null, ! ($item['repository']['private'] ?? false))
                && ! self::isRoutine((string) ($item['commit']['message'] ?? ''))) {
                $candidates[(string) $item['sha']] = true;
            }
        }

        $functional = [];
        $lookups = [];
        foreach (array_slice(array_keys($candidates), 0, self::MAX_SELF_LOOKUPS) as $sha) {
            $lookups[] = $this->cachedGet(self::API . "/repos/{$this->selfRepo}/commits/" . rawurlencode((string) $sha))->then(
                static function (array $body) use (&$functional, $sha): void {
                    foreach ((array) ($body['files'] ?? []) as $file) {
                        if (self::isSourceFile((string) ($file['filename'] ?? ''))) {
                            $functional[(string) $sha] = true;

                            return;
                        }
                    }
                },
                static fn() => null,
            );
        }

        return all($lookups)->then(function () use (&$functional): array {
            return $functional;
        });
    }

    /**
     * Whether a commit is the owner's work for the newsletter: never one of the
     * publisher's own commits, and in the bot's repository only a functional one.
     *
     * @param array<string, true> $functional
     */
    private function isWork(string $repo, string $sha, string $message, array $functional): bool
    {
        if (SitePublisher::isPublishCommit($message)) {
            return false;
        }

        return ! $this->isSelf($repo) || (! self::isRoutine($message) && isset($functional[$sha]));
    }

    /**
     * A commit that does not change what the code does, judged by its message:
     * merges, reverts of merges, docs, formatting, tests, typos, version bumps,
     * and conventional-commit types other than feat/fix/perf.
     */
    public static function isRoutine(string $message): bool
    {
        $first = trim((string) strtok(ltrim($message), "\n"));

        return $first === ''
            || (bool) preg_match('/^(docs?|chore|style|tests?|ci|build|refactor)(\([^)]*\))?!?:/i', $first)
            || (bool) preg_match('/^(merge|wip\b|bump|document|format|reformat|lint|typo|fix(es)? (a |the )?typos?|apply (php-cs-fixer|pint|cs fixes?|formatting)|update (the )?(readme|docs?|changelog|comments?))/i', $first)
            || (bool) preg_match('/^(add|update|fix|improve|expand)( the)? (tests?|docs?|documentation|readme|comments?|docblocks?)\b/i', $first);
    }

    /** A file whose change can change what the bot does: source code outside the tests. */
    public static function isSourceFile(string $path): bool
    {
        $path = strtolower($path);
        if (preg_match('#(^|/)(tests?|docs?|\.github|vendor|node_modules)/#', $path) || preg_match('#(^|/)\.[^/]+$#', $path)) {
            return false;
        }

        return (bool) preg_match('/\.(php|js|mjs|cjs|jsx|ts|tsx|py|sh|ps1|go|rs)$/', $path)
            && ! preg_match('/(test|spec)\.\w+$/', $path);
    }

    private function isSelf(string $repo): bool
    {
        return $this->selfRepo !== null && strcasecmp($repo, $this->selfRepo) === 0;
    }

    private function isPublishTarget(string $repo, string $branch): bool
    {
        foreach ($this->publishTargets as $target) {
            if (strcasecmp($repo, $target['repo']) === 0 && $branch === $target['branch']) {
                return true;
            }
        }

        return false;
    }

    /** `[owner/repo]`, saying when it is the newsletter bot itself. */
    private function label(string $repo): string
    {
        return $this->isSelf($repo) ? "[{$repo}, " . self::SELF_LABEL . ']' : "[{$repo}]";
    }

    /**
     * @param list<array<string, mixed>> $acc
     *
     * @return PromiseInterface<list<array<string, mixed>>>
     */
    private function fetchEvents(Window $window, int $page, array $acc): PromiseInterface
    {
        // The authenticated variant of this route includes the owner's private events.
        $url = self::API . '/users/' . rawurlencode($this->username) . "/events?per_page=100&page={$page}";

        return $this->http->get($url, $this->headers())->then(function (array $events) use ($window, $page, $acc): PromiseInterface {
            $acc = array_merge($acc, array_values($events));
            $last = end($events);
            $older = false;
            if (is_array($last) && is_string($last['created_at'] ?? null)) {
                try {
                    $older = new \DateTimeImmutable($last['created_at']) < $window->start;
                } catch (\Throwable) {
                }
            }

            if ($older || count($events) < 100 || $page >= self::MAX_EVENT_PAGES) {
                return resolve($acc);
            }

            return $this->fetchEvents($window, $page + 1, $acc);
        });
    }

    /** @return PromiseInterface<list<array<string, mixed>>> */
    private function searchCommits(Window $window): PromiseInterface
    {
        $utc = new \DateTimeZone('UTC');
        $range = $window->start->setTimezone($utc)->format('Y-m-d\TH:i:sP') . '..' . $window->end->setTimezone($utc)->format('Y-m-d\TH:i:sP');
        $query = 'author:' . $this->username . ' author-date:' . $range;
        $url = self::API . '/search/commits?per_page=100&sort=author-date&order=asc&q=' . rawurlencode($query);

        return $this->http->get($url, $this->headers())
            ->then(static fn(array $body): array => array_values((array) ($body['items'] ?? [])));
    }

    /** @return array<string, string> */
    private function headers(): array
    {
        $headers = ['Accept' => 'application/vnd.github+json', 'X-GitHub-Api-Version' => '2022-11-28'];
        if ($this->token) {
            $headers['Authorization'] = "Bearer {$this->token}";
        }

        return $headers;
    }

    private function keep(Window $window, mixed $timestamp, bool $public): bool
    {
        if (! is_string($timestamp) || (! $public && ! $this->includePrivate)) {
            return false;
        }
        try {
            return $window->contains(new \DateTimeImmutable($timestamp));
        } catch (\Throwable) {
            return false;
        }
    }

    private static function ref(mixed $number, mixed $title): string
    {
        $ref = $number !== null ? "#{$number}" : '';
        $cleanTitle = is_string($title) ? self::stripControlChars($title) : '';

        return trim($ref . ($cleanTitle !== '' ? " \"{$cleanTitle}\"" : ''));
    }

    private static function firstLine(string $text): string
    {
        return self::clip(strtok($text, "\n") ?: '', 140);
    }

    private static function clip(string $text, int $max): string
    {
        $text = trim((string) preg_replace('/\s+/', ' ', self::stripControlChars($text)));

        return mb_strlen($text) > $max ? mb_substr($text, 0, $max - 1) . '…' : $text;
    }

    private static function stripControlChars(string $text, bool $keepNewlines = false): string
    {
        return (string) preg_replace($keepNewlines ? '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/' : '/[\x00-\x1F\x7F]+/', '', $text);
    }
}
