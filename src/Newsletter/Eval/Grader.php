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

namespace Newsletter\Eval;

use Newsletter\Draft;

/**
 * Scores a written edition with checks a program can make: the newsletter's
 * known failures (repeated information, pull request numbers, claims of a
 * release nothing recorded, open work written up as done, numbers the sources
 * do not have, wording copied from earlier editions, self-justifying padding)
 * and whether it covers the projects that had news.
 *
 * Each check scores 0 to 1; the edition's score is their weighted mean, 0 when
 * the model could not write it at all. Repetition, references, and boilerplate
 * padding are checked on the model's own draft (`$raw`), before deterministic
 * cleanup strips them, so cleanup does not hide prompt regressions; the rest
 * are checked on what readers would see (`$final`).
 *
 * @since 1.0.0
 */
final class Grader
{
    /** How much each check counts towards the score. */
    public const WEIGHTS = [
        'duplication' => 3,
        'grounding' => 3,
        'unsupported_status' => 2,
        'open_as_done' => 2,
        'numbers' => 2,
        'coverage' => 2,
        'references' => 1,
        'previous_reuse' => 1,
        'padding' => 1,
        'headline' => 1,
    ];

    /** Claims that a change reached players, which only a recorded release or deployment supports. */
    private const LIVE = '/\b(?:now live|(?:is|are|went|goes) live|fully (?:integrated|implemented|deployed)|available to (?:all|every)\w*|visible to all|deployed|rolled out|in production)\b/i';

    /** Evidence that a release or deployment happened. */
    private const RELEASE_EVIDENCE = '/\b(?:published release|releas(?:e|ed) v?\d|tagged v?\d|deployed (?:to|on)|deployment (?:of|to)|went live)\b/i';

    /** Openings and hype the prompts forbid. */
    private const GENERIC = '/\b(?:busy (?:day|week)|productive (?:day|week|\w+day)|massive (?:day|update)|seamless(?:ly)?|robust|game[- ]chang(?:er|ing)|exciting times|stay tuned)\b/i';

    /** Self-reinforcing, self-justifying, or promotional filler sentences and recap headings. */
    private const SELF_JUSTIFYING = '/\b(?:collectively contribute(?:s)? to|engaging ecosystem|(?:reflects?|demonstrates?|underscores?|testament to) (?:a |an |our |their |the )?(?:ongoing |continued )?(?:commitment|dedication) to|(?:improves?|improving|enhances?|enhancing) the overall (?:user|player|gameplay|developer) experience|adds? a (?:new )?layer of (?:depth|immersion|realism)|players and developers alike|visually satisfying|thank you for being part of this journey)\b/i';

    /** Trailing recap section headings the format forbids. */
    private const SUMMARY_HEADING = '/^(?:summary(?:\s+of\s+[\w\s-]+)?|key\s+themes|conclusion|in\s+summary|closing\s+thoughts|final\s+thoughts|wrap[- ]?up|takeaways)$/i';

    /** Guesses about motives, feelings, popularity, or unstated details, which the sources never state. */
    private const SPECULATION = '/\b(?:(?:this|which|that) (?:activity |change )?(?:suggests|shows|highlights|indicates) that|remains? (?:active|popular)|continues? to (?:engage|enjoy)|finding enjoyment|players (?:love|enjoy)|while (?:no |the )?(?:specific |exact )?(?:details|changes) (?:were|are) (?:not )?(?:provided|detailed|given|available)|(?:this|which) likely (?:includes|involves|addresses|reflects)|expected to improve the overall)\b/i';

    /**
     * A sentence that only reports a change's status ("The update is live and ready
     * for use.", "The feature is fully implemented."): the stock line a small model
     * ends every section with, worded a little differently each time.
     */
    private const STATUS_ONLY = '/^(?:the|this|these|it|that)\b.{0,60}?\b(?:is|are|was|were|has been|have been|now)\b.{0,80}?\b(?:merged|live|implemented|integrated|available|ready(?: for use)?|in place|part of the (?:active )?(?:codebase|game))\b/i';

    /** Words a status-only sentence may hold besides its status. */
    private const STATUS_WORDS = ['change', 'changes', 'feature', 'features', 'update', 'updates', 'addition', 'fix', 'fixes', 'work', 'merged', 'live', 'fully', 'implemented', 'integrated', 'available', 'ready', 'place', 'part', 'active', 'codebase', 'game', 'players', 'player', 'users', 'everyone', 'implemented', 'pull', 'request', 'now', 'offering', 'already'];

    /** Words that present a change as done. */
    private const DONE = '/\b(?:merged|shipped|landed|ensures?|guarantees?|automatically|now,|now (?:does|has|lets|allows|keeps|shows|\w+s\b)|ha(?:s|ve) been (?:successfully )?(?:added|fixed|implemented|resolved)|was (?:added|fixed|merged|resolved))/i';

    /** Words that present a change as still proposed. */
    private const PROPOSED = '/\b(?:propos\w*|aims? to|open (?:pull request|for review)|in review|under review|in progress|awaiting|would|will)\b/i';

    /**
     * @return array{score: float, checks: array<string, array{score: float, detail: string}>}
     */
    public function grade(EvalCase $case, Draft $raw, Draft $final, ?string $fallback, int $words): array
    {
        if ($fallback !== null) {
            return ['score' => 0.0, 'checks' => ['written' => ['score' => 0.0, 'detail' => "the model did not write it: {$fallback}"]]];
        }

        $evidence = $case->evidence();
        $previous = implode("\n", array_map(static fn(array $p): string => (string) ($p['markdown'] ?? ''), $case->previous));
        $checks = [
            'duplication' => self::duplication($raw),
            'grounding' => self::grounding($final, $evidence . "\n" . $previous),
            'unsupported_status' => self::unsupportedStatus($final, $case),
            'open_as_done' => self::openAsDone($final, $case),
            'numbers' => self::numbers($final, $evidence . "\n" . $previous),
            'coverage' => self::coverage($final, $case),
            'references' => self::references($raw),
            'previous_reuse' => self::previousReuse($final, $case),
            'padding' => self::padding($raw, $final, $words, $evidence),
            'headline' => self::headline($final),
        ];
        $total = 0.0;
        foreach (self::WEIGHTS as $name => $weight) {
            $total += $weight * $checks[$name]['score'];
        }

        return ['score' => round($total / array_sum(self::WEIGHTS), 4), 'checks' => $checks];
    }

    /**
     * Share of the draft's sentence occurrences that say something new: not removed
     * by {@see Draft::withoutRepeats()}, not an exact copy of an earlier one, not in
     * a section about the same change as an earlier section, and not a second
     * status-only line. Occurrences, not distinct texts, so a sentence kept in one
     * place still counts as repeated where the cleanup removed its copy.
     */
    private static function duplication(Draft $raw): array
    {
        $occurrences = []; // [section index (-1 = opening), text]
        foreach (self::sentences($raw->intro) as $text) {
            $occurrences[] = [-1, $text];
        }
        foreach ($raw->sections as $n => $section) {
            foreach (self::sentences($section['body']) as $text) {
                $occurrences[] = [$n, $text];
            }
        }
        if ($occurrences === []) {
            return ['score' => 1.0, 'detail' => 'no sentences'];
        }

        $kept = $raw->withoutRepeats();
        $left = array_count_values(self::sentences($kept->intro . "\n" . implode("\n", array_column($kept->sections, 'body'))));
        $repeated = [];
        $seen = [];
        foreach ($occurrences as $i => [, $text]) {
            if (($left[$text] ?? 0) > 0) {
                $left[$text]--;
            } else {
                $repeated[$i] = true; // the cleanup removed this occurrence
            }
            if (isset($seen[$text])) {
                $repeated[$i] = true; // an exact copy of an earlier sentence
            }
            $seen[$text] = true;
        }

        // A section about the same change as an earlier one (most of its key words already used there) repeats it.
        $earlier = [];
        foreach ($raw->sections as $n => $section) {
            $words = array_unique(self::keyWords($section['title'] . ' ' . $section['body']));
            foreach ($earlier as $other) {
                if (count($words) >= 4 && count(array_intersect($words, $other)) >= 0.5 * min(count($words), count($other))) {
                    foreach ($occurrences as $i => [$part]) {
                        if ($part === $n) {
                            $repeated[$i] = true;
                        }
                    }
                    break;
                }
            }
            $earlier[] = $words;
        }

        // Status-only lines repeat the same point in new words; one may stand, the rest are repeats.
        $statusSeen = false;
        foreach ($occurrences as $i => [, $text]) {
            if (! isset($repeated[$i]) && self::isStatusOnly($text)) {
                if ($statusSeen) {
                    $repeated[$i] = true;
                }
                $statusSeen = true;
            }
        }

        ksort($repeated);
        $first = $repeated === [] ? '' : $occurrences[array_key_first($repeated)][1];

        return ['score' => round(1 - count($repeated) / count($occurrences), 4), 'detail' => $repeated === [] ? 'nothing repeated' : count($repeated) . ' of ' . count($occurrences) . ' sentences repeat: "' . self::clip($first) . '"'];
    }

    /**
     * Sections about something the sources never mention (a light day padded with
     * invented projects): a section that names things (capitalised words inside
     * its sentences, such as "Valithor" or "Bridge") none of which appear in the
     * sources or earlier editions. A section naming nothing is not judged.
     */
    private static function grounding(Draft $final, string $known): array
    {
        if ($final->sections === []) {
            return ['score' => 1.0, 'detail' => 'no sections'];
        }
        $known = strtolower($known);
        $invented = [];
        foreach ($final->sections as $section) {
            preg_match_all('/(?<=[a-z0-9,;:)] )[A-Z][A-Za-z0-9]{2,}/', $section['body'], $m);
            $names = array_values(array_unique(array_filter($m[0], static fn(string $n): bool => ! in_array($n, ['The', 'This', 'These', 'Players', 'Previously', 'Now'], true))));
            if ($names !== [] && array_filter($names, static fn(string $n): bool => str_contains($known, strtolower($n))) === []) {
                $invented[] = ($section['title'] !== '' ? $section['title'] : self::clip($section['body'], 40)) . ' (' . implode(', ', $names) . ')';
            }
        }

        return ['score' => round(1 - count($invented) / count($final->sections), 4), 'detail' => $invented === [] ? 'every section is about something in the sources' : 'not in the sources: ' . implode('; ', $invented)];
    }

    /**
     * "Live", "deployed" or "available to all" claims. A recorded release or
     * deployment supports claims about its own project only (a DiscordPHP release
     * says nothing about a Civ13 change): a claim passes when its sentence or
     * section names a project whose source line records one. Release evidence that
     * names no project supports no claim.
     */
    private static function unsupportedStatus(Draft $final, EvalCase $case): array
    {
        $released = [];
        foreach ($case->reports as $report) {
            foreach ($report->highlights as $line) {
                if (preg_match('/^\[[\w.-]+\/([\w.-]+)\]/', $line, $m)
                    && (preg_match('/\b(?:published|released) (?:release|v?\d)/i', $line) || preg_match(self::RELEASE_EVIDENCE, $line))) {
                    $released[] = strtolower($m[1]);
                }
            }
        }

        $unsupported = [];
        foreach (array_merge([$final->headline . ".\n" . $final->intro], array_column($final->sections, 'body')) as $n => $part) {
            $context = strtolower(($n > 0 ? $final->sections[$n - 1]['title'] . ' ' : '') . $part);
            foreach (self::sentences($part) as $sentence) {
                if (! preg_match(self::LIVE, $sentence)) {
                    continue;
                }
                $named = array_filter($released, static fn(string $project): bool => str_contains(strtolower($sentence), $project) || str_contains($context, $project));
                if ($named === []) {
                    $unsupported[] = $sentence;
                }
            }
        }

        return ['score' => $unsupported === [] ? 1.0 : 0.0, 'detail' => $unsupported === []
            ? ($released === [] ? 'no live/deployed claim' : 'live claims only about released ' . implode(', ', array_unique($released)))
            : 'claims it is live with no release of it recorded: "' . self::clip($unsupported[0]) . '"'];
    }

    /** An open pull request written up as merged or done. */
    private static function openAsDone(Draft $final, EvalCase $case): array
    {
        // Open work: pull requests the owner opened, and any pull request (opened, reviewed …) whose details record it as open.
        $open = [];
        foreach ($case->reports as $report) {
            foreach ($report->highlights as $line) {
                if (preg_match('/\bopened pull request\b[^"]*"([^"]+)"/i', $line, $m) && ! preg_match('/\bmerged\b/i', $line)) {
                    $open[$m[1]] = true;
                }
            }
            foreach ($report->details as $detail) {
                if (preg_match('/^[\w.-]+\/[\w.-]+#\d+ "([^"]+)" \((open|merged|closed)\b/i', $detail, $m)) {
                    if (strtolower($m[2]) === 'open') {
                        $open[$m[1]] = true;
                    } else {
                        unset($open[$m[1]]);
                    }
                }
            }
        }
        $open = array_keys($open);
        if ($open === []) {
            return ['score' => 1.0, 'detail' => 'no open pull requests'];
        }
        $sentences = self::sentences($final->toMarkdown());
        $wrong = [];
        foreach ($open as $title) {
            $key = self::keyWords($title);
            foreach ($sentences as $sentence) {
                $words = self::keyWords($sentence);
                if (count($key) >= 2 && count(array_intersect($key, $words)) >= 0.5 * count($key)
                    && preg_match(self::DONE, $sentence) && ! preg_match(self::PROPOSED, $sentence)) {
                    $wrong[] = "\"{$title}\" as done: \"" . self::clip($sentence) . '"';
                    break;
                }
            }
        }

        return ['score' => round(1 - count($wrong) / count($open), 4), 'detail' => $wrong === [] ? count($open) . ' open pull request(s) kept as proposals' : implode('; ', $wrong)];
    }

    /** Numbers in the draft that the sources and earlier editions do not have. */
    private static function numbers(Draft $final, string $known): array
    {
        preg_match_all('/(?<![\w.#\/-])\d+(?:[.,]\d+)?(?:%|st|nd|rd|th)?(?![\w\/-])/u', $final->toMarkdown(), $m);
        $numbers = array_values(array_unique($m[0]));
        if ($numbers === []) {
            return ['score' => 1.0, 'detail' => 'no numbers'];
        }
        $unsupported = array_values(array_filter($numbers, static fn(string $n): bool => ! preg_match('/(?<![\d.])' . preg_quote(rtrim($n, '%stndrh'), '/') . '(?![\d])/', $known)));

        return ['score' => round(1 - count($unsupported) / count($numbers), 4), 'detail' => $unsupported === [] ? count($numbers) . ' number(s), all in the sources' : 'not in the sources: ' . implode(', ', $unsupported)];
    }

    /** Projects with news in the sources that the draft names. */
    private static function coverage(Draft $final, EvalCase $case): array
    {
        $projects = [];
        foreach ($case->reports as $report) {
            if ($report->contextOnly) {
                continue;
            }
            foreach ($report->highlights as $line) {
                if (preg_match('/^\[([\w.-]+)\/([\w.-]+)/', $line, $m)) {
                    $projects[strtolower($m[2])] = $m[2];
                }
            }
        }
        if ($projects === []) {
            return ['score' => 1.0, 'detail' => 'no projects to cover'];
        }
        $text = strtolower($final->toMarkdown());
        $missing = array_values(array_filter($projects, static function (string $name) use ($text): bool {
            foreach (array_merge([strtolower($name)], array_filter(preg_split('/[-_.]/', strtolower($name)) ?: [], static fn(string $p): bool => strlen($p) > 2)) as $part) {
                if (str_contains($text, $part)) {
                    return false;
                }
            }

            return true;
        }));

        return ['score' => round(1 - count($missing) / count($projects), 4), 'detail' => $missing === [] ? 'covers ' . implode(', ', $projects) : 'never mentions ' . implode(', ', $missing)];
    }

    private static function references(Draft $raw): array
    {
        $count = Draft::referenceCount($raw->toMarkdown());

        return ['score' => $count === 0 ? 1.0 : 0.0, 'detail' => $count === 0 ? 'no pull request numbers' : "{$count} pull request/issue number(s)"];
    }

    /** Sentences that copy a run of seven or more words from an earlier edition. */
    private static function previousReuse(Draft $final, EvalCase $case): array
    {
        $sentences = self::sentences($final->toMarkdown());
        if ($case->previous === [] || $sentences === []) {
            return ['score' => 1.0, 'detail' => 'no earlier editions'];
        }
        $earlier = implode("\n", array_map(static fn(array $p): string => (string) ($p['markdown'] ?? ''), $case->previous));
        $copied = array_values(array_filter($sentences, static fn(string $s): bool => self::sharesRun($s, $earlier)));

        return ['score' => round(1 - count($copied) / count($sentences), 4), 'detail' => $copied === [] ? 'no wording copied from earlier editions' : count($copied) . ' sentence(s) copy an earlier edition: "' . self::clip($copied[0]) . '"'];
    }

    /**
     * Forbidden openings, hype, self-justifying filler, recap summary sections,
     * speculation, and length well past the target or past what the sources can support.
     */
    private static function padding(Draft $raw, Draft $final, int $words, string $evidence): array
    {
        $rawMarkdown = $raw->toMarkdown();
        $finalMarkdown = $final->toMarkdown();
        $combined = $rawMarkdown . "\n" . $finalMarkdown;
        $count = str_word_count(strip_tags($finalMarkdown));
        $supported = max(250, (int) (2.5 * str_word_count($evidence)));
        $problems = [];

        if (preg_match_all(self::GENERIC, $combined, $m) > 0) {
            $problems[] = 'generic or hype: ' . implode(', ', array_unique($m[0]));
        }
        if (preg_match_all(self::SELF_JUSTIFYING, $combined, $j) > 0) {
            $problems[] = 'self-justifying filler: ' . implode(', ', array_unique($j[0]));
        }
        foreach (array_merge($raw->sections, $final->sections) as $section) {
            if (preg_match(self::SUMMARY_HEADING, trim($section['title']))) {
                $problems[] = 'summary section: ' . $section['title'];
                break;
            }
        }
        if (preg_match_all(self::SPECULATION, $combined, $s) > 0) {
            $problems[] = 'speculation: ' . implode(', ', array_unique($s[0]));
        }
        if ($count > 1.2 * $words) {
            $problems[] = "{$count} words against a target of {$words}";
        } elseif ($count > $supported) {
            $problems[] = "{$count} words from sources that support about {$supported}";
        }

        return ['score' => $problems === [] ? 1.0 : 0.0, 'detail' => $problems === [] ? "{$count} words, no hype" : implode('; ', $problems)];
    }

    private static function headline(Draft $final): array
    {
        $headline = $final->headline;
        $problems = [];
        if (preg_match('/^\s*daily recap\b/i', $headline)) {
            $problems[] = 'just "Daily recap"';
        }
        if (str_word_count($headline) > 14) {
            $problems[] = str_word_count($headline) . ' words';
        }
        if (substr_count($headline, ',') >= 2) {
            $problems[] = 'a roundup of names';
        }

        return ['score' => $problems === [] ? 1.0 : 0.0, 'detail' => $problems === [] ? "\"{$headline}\"" : "\"{$headline}\": " . implode(', ', $problems)];
    }

    private static function isStatusOnly(string $sentence): bool
    {
        if (! preg_match(self::STATUS_ONLY, $sentence)) {
            return false;
        }
        $rest = array_diff(self::keyWords($sentence), self::STATUS_WORDS);

        return count($rest) <= 3;
    }

    /** @return list<string> */
    private static function sentences(string $text): array
    {
        $out = [];
        foreach (explode("\n", $text) as $line) {
            $line = trim((string) preg_replace('/^#+\s*|^\s*[-*]\s+|^—\s*/', '', $line));
            foreach (preg_split('/(?<=[.!?])\s+/', $line) ?: [] as $sentence) {
                if (trim($sentence) !== '') {
                    $out[] = trim($sentence);
                }
            }
        }

        return $out;
    }

    /** @return list<string> */
    private static function keyWords(string $text): array
    {
        $words = preg_split('/[^a-z0-9]+/', strtolower($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_unique(array_filter($words, static fn(string $w): bool => strlen($w) > 3 && ! in_array($w, ['with', 'from', 'that', 'this', 'when', 'into', 'after', 'before', 'their', 'have', 'been'], true))));
    }

    private static function sharesRun(string $a, string $b, int $run = 7): bool
    {
        $words = static fn(string $s): array => preg_split('/[^a-z0-9-]+/', strtolower($s), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $x = $words($a);
        $joined = ' ' . implode(' ', $words($b)) . ' ';
        for ($i = 0; $i + $run <= count($x); $i++) {
            if (str_contains($joined, ' ' . implode(' ', array_slice($x, $i, $run)) . ' ')) {
                return true;
            }
        }

        return false;
    }

    private static function clip(string $text, int $max = 90): string
    {
        return mb_strlen($text) > $max ? mb_substr($text, 0, $max - 1) . '…' : $text;
    }
}
