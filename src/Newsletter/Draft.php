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

namespace Newsletter;

/**
 * One newsletter, as structured text: a headline, an intro, titled sections
 * and a sign-off.
 *
 * The local model writes and revises it as plain Markdown ({@see fromMarkdown()}),
 * which small models handle far more reliably than a JSON schema. Keeping it
 * structured once parsed lets the renderer respect Discord's size limits.
 *
 * @since 1.0.0
 */
final class Draft
{
    public const MAX_SECTIONS = 8;
    public const MAX_HEADLINE = 120;
    public const MAX_SECTION_BODY = 3000;

    /**
     * @param list<array{title: string, body: string}> $sections
     */
    public function __construct(
        public readonly string $headline,
        public readonly string $intro,
        public readonly array $sections,
        public readonly string $signoff = '',
    ) {}

    /**
     * Parses a model reply written as Markdown (or, tolerated, as a JSON draft).
     *
     * @throws \InvalidArgumentException When no usable draft can be found.
     */
    public static function fromLlmText(string $reply): self
    {
        $trimmed = trim((string) preg_replace('/^```(?:json)\s*|\s*```$/i', '', trim($reply)));
        if (str_starts_with($trimmed, '{')) {
            return self::fromLlmJson($trimmed);
        }

        return self::fromMarkdown($reply);
    }

    /**
     * Parses the newsletter Markdown the writer asks for:
     *
     *     # Headline
     *     Opening paragraph(s).
     *     ## Optional section title
     *     Paragraph(s).
     *     — Sign-off
     *
     * Chatter before the headline ("Sure, here it is:") and code fences are
     * dropped. Without a `#` headline, the first line becomes the headline.
     *
     * @throws \InvalidArgumentException When there is no headline or no body.
     */
    public static function fromMarkdown(string $text): self
    {
        $text = str_replace("\r\n", "\n", trim($text));
        if (preg_match('/```(?:markdown|md)?\s*\n(#.+?)\n```/is', $text, $fenced)) {
            $text = trim($fenced[1]);
        } else {
            $text = trim((string) preg_replace('/^```\w*\n|\n```$/', '', $text));
        }
        $lines = explode("\n", $text);

        // The headline: the first "# " line, or else the first non-empty line.
        $headline = '';
        foreach ($lines as $i => $line) {
            if (preg_match('/^#\s+(.+)$/', trim($line), $m)) {
                $headline = $m[1];
                $lines = array_slice($lines, $i + 1);
                break;
            }
        }
        if ($headline === '') {
            while ($lines && trim($lines[0]) === '') {
                array_shift($lines);
            }
            $headline = trim((string) preg_replace('/^[#*\s]+|[*\s]+$/', '', (string) array_shift($lines)));
        }

        // The sign-off: a last line starting with a dash ("— See you tomorrow"),
        // or a standalone dash line followed by a single sign-off line ("—\nThe team").
        $signoff = '';
        while ($lines && in_array(trim((string) end($lines)), ['', '---', '***'], true)) {
            array_pop($lines);
        }
        if ($lines && preg_match('/^\s*(?:—|–|--)\s*(.+)$/u', (string) end($lines), $m)) {
            $signoff = $m[1];
            array_pop($lines);
        } elseif (
            count($lines) >= 2
            && preg_match('/^\s*(?:—|–|--)\s*$/u', $lines[count($lines) - 2])
            && ($tail = trim((string) end($lines))) !== ''
            && ! preg_match('/^(?:#|[-*+]\s|\d+\.\s)/', $tail)
        ) {
            $signoff = $tail;
            array_pop($lines);
            array_pop($lines);
        }
        while ($lines && in_array(trim((string) end($lines)), ['', '---', '***', '—', '–', '--'], true)) {
            array_pop($lines);
        }

        $intro = [];
        $sections = [];
        $current = null;
        foreach ($lines as $line) {
            if (preg_match('/^#{2,4}\s+(.+)$/', trim($line), $m)) {
                if ($current !== null) {
                    $sections[] = $current;
                }
                $current = ['title' => trim($m[1], ' *'), 'body' => ''];
            } elseif (trim($line) === '---') {
                continue;
            } elseif ($current !== null) {
                $current['body'] .= $line . "\n";
            } else {
                $intro[] = $line;
            }
        }
        if ($current !== null) {
            $sections[] = $current;
        }

        return self::fromArray([
            'headline' => $headline,
            'intro' => implode("\n", $intro),
            'sections' => $sections,
            'signoff' => $signoff,
        ]);
    }

    /**
     * Parses a model reply. Tolerates code fences and chatter around the JSON
     * object, which small local models add even when asked not to.
     *
     * @throws \InvalidArgumentException When no usable draft can be found.
     */
    public static function fromLlmJson(string $reply): self
    {
        $json = trim($reply);
        $json = (string) preg_replace('/^```(?:json)?\s*|\s*```$/i', '', $json);
        $decoded = json_decode($json, true);
        if (! is_array($decoded)) {
            $start = strpos($json, '{');
            $end = strrpos($json, '}');
            if ($start !== false && $end !== false && $end > $start) {
                $decoded = json_decode(substr($json, $start, $end - $start + 1), true);
            }
        }
        if (! is_array($decoded)) {
            throw new \InvalidArgumentException('The reply was not a JSON object.');
        }

        return self::fromArray($decoded);
    }

    /**
     * @param array<string, mixed> $data
     *
     * @throws \InvalidArgumentException When required fields are missing or empty.
     */
    public static function fromArray(array $data): self
    {
        $headline = self::clean($data['headline'] ?? $data['title'] ?? '');
        if ($headline === '') {
            throw new \InvalidArgumentException('The draft has no headline.');
        }

        $sections = [];
        foreach ((array) ($data['sections'] ?? []) as $section) {
            if (! is_array($section)) {
                continue;
            }
            $title = self::clean($section['title'] ?? $section['heading'] ?? '');
            $body = self::clean($section['body'] ?? $section['content'] ?? '', true);
            if ($body !== '') {
                $sections[] = ['title' => mb_substr($title, 0, 100), 'body' => mb_substr($body, 0, self::MAX_SECTION_BODY)];
            }
        }
        $intro = self::clean($data['intro'] ?? '', true);
        if ($sections === [] && $intro === '') {
            throw new \InvalidArgumentException('The draft has no content.');
        }

        return new self(
            mb_substr($headline, 0, self::MAX_HEADLINE),
            $intro,
            array_slice($sections, 0, self::MAX_SECTIONS),
            self::clean($data['signoff'] ?? '', true),
        );
    }

    /** @return array{headline: string, intro: string, sections: list<array{title: string, body: string}>, signoff: string} */
    public function toArray(): array
    {
        return ['headline' => $this->headline, 'intro' => $this->intro, 'sections' => $this->sections, 'signoff' => $this->signoff];
    }

    /** A pull request, issue or commit reference: `owner/repo#123`, `PR #123`, `#123`, or `commit 9411699`. */
    private const REFERENCE = '(?:\b[\w.-]+\/[\w.-]+#\d+\b|\b(?:PRs?|pull requests?|issues?)\s*#?\d+\b|\bcommits?\s+`?(?=[0-9a-f]*\d)[0-9a-f]{7,40}`?\b|(?<![\w&\/])#\d{2,}\b)';

    /**
     * Words that, with references, make up a sentence that only says which pull
     * requests carried the work ("These changes were implemented through …").
     */
    private const REFERENCE_FILLER = [
        'a', 'an', 'and', 'are', 'as', 'both', 'by', 'change', 'changes', 'commit', 'commits', 'delivered', 'did', 'done',
        'fix', 'fixes', 'for', 'from', 'implemented', 'in', 'included', 'introduced', 'is', 'issue', 'issues', 'it', 'its',
        'landed', 'made', 'merged', 'of', 'part', 'pr', 'prs', 'pull', 'request', 'requests', 'see', 'shipped', 'that',
        'the', 'their', 'these', 'this', 'those', 'through', 'two', 'update', 'updates', 'via', 'was', 'were', 'with', 'work',
    ];

    /** Section headings that only recap other sections instead of reporting a project or change. */
    private const SUMMARY_HEADING = '/^(?:summary(?:\s+of\s+[\w\s-]+)?|key\s+themes|conclusion|in\s+summary|closing\s+thoughts|final\s+thoughts|overall\s+(?:impact|summary)|wrap[- ]?up|key\s+takeaways|takeaways)$/i';

    /**
     * Self-reinforcing, self-justifying, or pure missing-detail speculation sentences
     * that small models append after stating a change.
     */
    private const BOILERPLATE_SENTENCES = [
        '/\bcollectively contribute(?:s)? to\b/i',
        '/\b(?:reflects?|demonstrates?|underscores?|testament to) (?:a |an |our |their |the )?(?:ongoing |continued )?(?:commitment|dedication) to\b/i',
        '/\b(?:robust and engaging|cohesive and engaging) (?:ecosystem|experience|environment|platform)\b/i',
        '/\bwhile (?:no |the )?(?:specific |exact )?(?:details|changes) (?:were|are) (?:not )?(?:provided|detailed|given|available|specified)\b/i',
        '/\b(?:branch creation|merged pull requests?) (?:indicates?|suggests?) that (?:this |the )?(?:integration|system|project|feature|work) is (?:in progress|being actively developed)\b/i',
        '/^(?:these|this|together,? these|overall,? these) (?:changes|updates|improvements|additions|enhancements|fixes) (?:significantly )?(?:ensure|make|provide|offer|deliver|create|bring|contribute|help|improve|enhance)\b[^.!?]*\b(?:overall (?:user|player|gameplay|developer) experience|more (?:immersive|engaging|enjoyable|satisfying) (?:and (?:stable|dynamic|interactive|realistic) )?(?:experience|ecosystem|gameplay|environment)?|both players and developers|players and developers alike)\b[^.!?]*[.!?]?$/i',
        '/^(?:developers|players|users|server (?:hosts|admins))(?: and (?:developers|players|users|contributors|testers))? (?:working on|who (?:rely on|use|operate|engage with|manage))\b[^.!?]*\b(?:will (?:also )?(?:benefit from|appreciate)|may (?:also )?(?:find (?:this|these) [^.!?]*useful|benefit from))\b[^.!?]*[.!?]?$/i',
    ];

    /** Promotional, fake-team, or unsupported live-status sign-offs invented by small models. */
    private const BOILERPLATE_SIGNOFF = '/(?:\bthe\s+\w+\s+team\b|\bthank you for being part of this journey\b|\bstay tuned\b|\bcommitted to making\b|\bevolving to better serve\b|\bthis edition is now live\b|\ba new feature is in progress\b)/i';

    /**
     * The same draft without pull request, issue or commit references, which a
     * small model adds to fill space ("These changes were implemented through
     * pull requests Civ13/Civ13#8556 and Civ13/Civ13#8557."): a sentence made of
     * nothing but references and filler words is dropped, and a reference inside
     * a sentence that says something else is taken out of it.
     */
    public function withoutReferences(): self
    {
        $sections = array_values(array_filter(
            array_map(static fn(array $s): array => ['title' => $s['title'], 'body' => self::stripReferences($s['body'])], $this->sections),
            static fn(array $s): bool => trim($s['body']) !== '',
        ));
        $intro = self::stripReferences($this->intro);
        if ($sections === [] && $intro === '') {
            return $this; // never strip a draft down to nothing
        }

        return new self(trim(self::removeReferences($this->headline)) ?: $this->headline, $intro, $sections, self::stripReferences($this->signoff));
    }

    /**
     * Strips self-reinforcing editorializing sentences, missing-detail speculation,
     * trailing "Summary of Key Themes" recap sections, and promotional sign-offs
     * without ever emptying a draft or a concrete section.
     */
    public function withoutBoilerplate(): self
    {
        $filteredSections = $this->sections;
        if (count($filteredSections) > 1 || $this->intro !== '') {
            $nonSummary = array_values(array_filter(
                $filteredSections,
                static fn(array $s): bool => ! preg_match(self::SUMMARY_HEADING, trim($s['title'])),
            ));
            if ($nonSummary !== [] || $this->intro !== '') {
                $filteredSections = $nonSummary;
            }
        }

        $sections = [];
        foreach ($filteredSections as $section) {
            $cleaned = self::stripBoilerplateSentences($section['body']);
            $sections[] = ['title' => $section['title'], 'body' => $cleaned !== '' ? $cleaned : $section['body']];
        }

        $intro = self::stripBoilerplateSentences($this->intro);
        if ($intro === '' && $this->intro !== '' && $sections === []) {
            $intro = $this->intro;
        }

        $signoff = preg_match(self::BOILERPLATE_SIGNOFF, $this->signoff) ? '' : self::stripBoilerplateSentences($this->signoff);

        return new self($this->headline, $intro, $sections, $signoff);
    }

    /** Words too common to show that two sentences say the same thing. */
    private const STOPWORDS = [
        'a', 'about', 'after', 'all', 'also', 'an', 'and', 'any', 'are', 'as', 'at', 'be', 'been', 'being', 'but', 'by',
        'can', 'could', 'do', 'does', 'each', 'for', 'from', 'had', 'has', 'have', 'how', 'i', 'in', 'into', 'is', 'it',
        'its', 'just', 'more', 'most', 'my', 'new', 'no', 'not', 'now', 'of', 'on', 'one', 'or', 'our', 'out', 'over',
        'so', 'some', 'such', 'than', 'that', 'the', 'their', 'them', 'then', 'there', 'these', 'they', 'this', 'those',
        'through', 'to', 'two', 'up', 'us', 'very', 'was', 'way', 'we', 'were', 'what', 'when', 'which', 'while', 'who',
        'will', 'with', 'would', 'you', 'your',
    ];

    /** Words that make a shared run a status phrase, the mark of a stock line. */
    private const STATUS_WORDS = ['integrated', 'implemented', 'live', 'available', 'visible', 'merged', 'deployed', 'released', 'ready'];

    /** Words that turn a statement into a different fact ("can" / "cannot"); "t" is what {@see words()} leaves of "can't". */
    private const NEGATIONS = ['not', 'no', 'never', 'cannot', 'without', 't'];

    /** Words in a row two sentences must share to count as the same sentence pattern. */
    private const SHARED_RUN = 7;

    /**
     * The same draft with what it already said taken out, which a small model
     * repeats to fill space:
     *  - a stock sentence that recurs, with the same run of words, in three or
     *    more parts of the draft ("This change is now fully integrated into the
     *    game and should be visible to all …" closing every section) is dropped
     *    wherever it appears;
     *  - a sentence repeated almost word for word in two parts is kept once: in
     *    the section, not the opening, else in the earlier section;
     *  - an opening sentence, after the first (the lead), whose key words mostly
     *    reappear in one section is a preview of that section, and the section
     *    says it in full.
     * The opening keeps at least one sentence, and a section is never emptied.
     */
    public function withoutRepeats(): self
    {
        // Every sentence of the opening (part 0) and the sections (parts 1…), as [part, line, index, text, words].
        $parts = array_merge([$this->intro], array_column($this->sections, 'body'));
        $sentences = [];
        foreach ($parts as $part => $text) {
            foreach (explode("\n", $text) as $line => $content) {
                foreach (preg_split('/(?<=[.!?])\s+/', $content) ?: [] as $index => $sentence) {
                    if (trim($sentence) !== '') {
                        $sentences[] = ['part' => $part, 'line' => $line, 'index' => $index, 'text' => $sentence, 'words' => self::words($sentence)];
                    }
                }
            }
        }

        // Group sentences in different parts that share a long run of words.
        $group = array_keys($sentences);
        $find = static function (int $i) use (&$group): int {
            while ($group[$i] !== $i) {
                $i = $group[$i] = $group[$group[$i]];
            }

            return $i;
        };
        $nearCopies = [];
        $statusRuns = []; // pairs whose shared run is a status phrase ("…is now fully integrated…")
        foreach ($sentences as $i => $a) {
            foreach ($sentences as $j => $b) {
                if ($j <= $i || $a['part'] === $b['part']) {
                    continue;
                }
                $shared = self::sharedWords($a['words'], $b['words']);
                if (count($shared) < self::SHARED_RUN) {
                    continue;
                }
                $group[$find($j)] = $find($i);
                // A stock line is a status phrase followed by nothing, or by who it is for ("… visible to all
                // users who rely on the NanoUI"), not by a fact ("… available to all players to deploy ladders").
                if (array_intersect($shared, self::STATUS_WORDS) !== []) {
                    foreach ([$i => $a, $j => $b] as $k => $s) {
                        if (self::isStockTail(self::after($s['words'], $shared))) {
                            $statusRuns[$k] = true;
                        }
                    }
                }
                // A copy adds nothing: "deploy the ladder" and "retract the ladder" each add a fact, so neither is one.
                $onlyA = array_diff(self::keyWords($a['words']), $b['words']);
                $onlyB = array_diff(self::keyWords($b['words']), $a['words']);
                if (count($shared) >= 0.6 * min(count($a['words']), count($b['words'])) && ($onlyA === [] || $onlyB === [])) {
                    // The one to drop: the one that adds nothing ("… the ladder" beside "… the ladder during combat").
                    $nearCopies[] = [$i, $j, $onlyA === [] && $onlyB !== [] ? $i : ($onlyB === [] && $onlyA !== [] ? $j : null)];
                }
            }
        }
        $drop = [];
        $members = [];
        foreach (array_keys($sentences) as $i) {
            $members[$find($i)][] = $i;
        }
        foreach ($members as $ids) {
            // A stock line recurs in three or more parts around a status phrase. A shared opening alone
            // ("Players can now click on the landing tile to …") can end in a different fact each time.
            $stock = array_filter($ids, static fn(int $i): bool => isset($statusRuns[$i]));
            if (count(array_unique(array_map(static fn(int $i): int => $sentences[$i]['part'], $stock))) >= 3) {
                $drop += array_fill_keys($stock, true);
            }
        }
        foreach ($nearCopies as [$i, $j, $emptier]) {
            if (! isset($drop[$i]) && ! isset($drop[$j])) {
                // A copy in the opening goes (the section explains it); between sections, the one that adds
                // nothing goes, else the later one ($i comes first).
                $drop[$sentences[$i]['part'] === 0 ? $i : ($emptier ?? $j)] = true;
            }
        }

        // Opening sentences that preview a section. The first is the edition's lead, which names the main change.
        $lead = array_key_first(array_filter($sentences, static fn(array $s): bool => $s['part'] === 0));
        $sectionWords = [];
        foreach ($sentences as $s) {
            if ($s['part'] > 0) {
                $sectionWords[$s['part']] = array_merge($sectionWords[$s['part']] ?? [], self::keyWords($s['words']));
            }
        }
        foreach ($sentences as $i => $s) {
            $key = array_unique(self::keyWords($s['words']));
            if ($s['part'] !== 0 || $i === $lead || count($key) < 4) {
                continue;
            }
            $negations = array_values(array_intersect($s['words'], self::NEGATIONS));
            $restriction = $negations !== [];
            foreach ($sectionWords as $part => $words) {
                // A restriction ("Players cannot retract the ladder …") is a preview only of a section sentence
                // that states every word of it, not of one that shares its topic ("… cannot deploy the ladder …").
                if ($restriction) {
                    foreach ($sentences as $t) {
                        // Every word of it, the negation included: "do not retract" is not "can retract".
                        if ($t['part'] === $part && array_diff($key, $t['words']) === [] && array_diff($negations, $t['words']) === []) {
                            $drop[$i] = true;
                            break 2;
                        }
                    }
                    continue;
                }
                if (count(array_intersect($key, $words)) >= 0.6 * count($key)) {
                    $drop[$i] = true;
                    break;
                }
            }
        }

        // Rebuild each part from what is left, never emptying one.
        $rebuilt = [];
        foreach ($parts as $part => $text) {
            $lines = explode("\n", $text);
            $kept = array_fill_keys(array_keys($lines), []);
            $any = false;
            foreach ($sentences as $i => $s) {
                if ($s['part'] === $part && ! isset($drop[$i])) {
                    $kept[$s['line']][] = $s['text'];
                    $any = true;
                }
            }
            if (! $any) {
                if ($part === 0 && $text !== '') {
                    $first = array_values(array_filter($sentences, static fn(array $s): bool => $s['part'] === 0))[0]['text'];
                    $rebuilt[] = $first; // the opening keeps its first sentence
                } else {
                    $rebuilt[] = $text;
                }
                continue;
            }
            $out = [];
            foreach ($lines as $n => $line) {
                if (trim($line) === '') {
                    $out[] = '';
                } elseif ($kept[$n] !== []) {
                    $out[] = rtrim(implode(' ', $kept[$n]));
                }
            }
            $rebuilt[] = trim((string) preg_replace("/\n{3,}/", "\n\n", implode("\n", $out)));
        }

        $sections = [];
        foreach ($this->sections as $n => $section) {
            $sections[] = ['title' => $section['title'], 'body' => $rebuilt[$n + 1]];
        }

        return new self($this->headline, $rebuilt[0], $sections, $this->signoff);
    }

    /** @return list<string> A sentence's words, lowercased, without Markdown or a plural "s". */
    private static function words(string $sentence): array
    {
        $words = preg_split('/[^a-z0-9-]+/', strtolower(str_replace(['*', '`', '_'], '', $sentence)), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_map(static fn(string $w): string => strlen($w) > 3 && str_ends_with($w, 's') && ! str_ends_with($w, 'ss') ? substr($w, 0, -1) : $w, $words);
    }

    /**
     * @param list<string> $words
     *
     * @return list<string> The words that carry meaning.
     */
    private static function keyWords(array $words): array
    {
        return array_values(array_filter($words, static fn(string $w): bool => strlen($w) > 2 && ! in_array($w, self::STOPWORDS, true)));
    }

    /**
     * @param list<string> $words
     * @param list<string> $run   A run of consecutive words inside `$words`.
     *
     * @return list<string> The words after that run.
     */
    private static function after(array $words, array $run): array
    {
        for ($k = 0; $k + count($run) <= count($words); $k++) {
            if (array_slice($words, $k, count($run)) === $run) {
                return array_slice($words, $k + count($run));
            }
        }

        return $words;
    }

    /**
     * What may follow a stock status phrase: nothing, or who it is for ("users who
     * rely on the NanoUI", "contributors involved in localization"), never a fact
     * or condition of its own ("to deploy ladders", "when climbing ladders").
     *
     * @param list<string> $tail
     */
    private static function isStockTail(array $tail): bool
    {
        return $tail === [] || (count($tail) <= 14 && (bool) array_intersect(array_slice($tail, 0, 4), ['who', 'involved']));
    }

    /**
     * @param list<string> $a
     * @param list<string> $b
     *
     * @return list<string> The longest run of words both sentences have in the same order.
     */
    private static function sharedWords(array $a, array $b): array
    {
        $best = 0;
        $end = 0;
        $previous = array_fill(0, count($b) + 1, 0);
        foreach ($a as $i => $wordA) {
            $current = [0];
            foreach ($b as $j => $wordB) {
                $current[$j + 1] = $wordA === $wordB ? $previous[$j] + 1 : 0;
                if ($current[$j + 1] > $best) {
                    [$best, $end] = [$current[$j + 1], $i];
                }
            }
            $previous = $current;
        }

        return array_slice($a, $end - $best + 1, $best);
    }

    /** How many pull request, issue or commit references `$text` holds. */
    public static function referenceCount(string $text): int
    {
        return (int) preg_match_all('/' . self::REFERENCE . '/i', $text);
    }

    private static function stripBoilerplateSentences(string $text): string
    {
        if (trim($text) === '') {
            return '';
        }

        $lines = [];
        foreach (explode("\n", $text) as $line) {
            if (trim($line) === '') {
                $lines[] = '';
                continue;
            }
            if (preg_match('/^\s*(?:[-*]|\d+\.)\s+/', $line)) {
                if (! self::isBoilerplateSentence(trim((string) preg_replace('/^\s*(?:[-*]|\d+\.)\s+/', '', $line)))) {
                    $lines[] = $line;
                }
                continue;
            }
            $sentences = preg_split('/(?<=[.!?])\s+/', $line) ?: [$line];
            $kept = [];
            foreach ($sentences as $sentence) {
                if (! self::isBoilerplateSentence(trim($sentence))) {
                    $kept[] = $sentence;
                }
            }
            if ($kept !== []) {
                $lines[] = rtrim(implode(' ', $kept));
            }
        }

        return trim((string) preg_replace("/\n{3,}/", "\n\n", implode("\n", $lines)));
    }

    private static function isBoilerplateSentence(string $sentence): bool
    {
        if ($sentence === '') {
            return false;
        }
        foreach (self::BOILERPLATE_SENTENCES as $pattern) {
            if (preg_match($pattern, $sentence)) {
                return true;
            }
        }

        return false;
    }

    private static function stripReferences(string $text): string
    {
        if (! preg_match('/' . self::REFERENCE . '/i', $text)) {
            return $text;
        }

        $lines = [];
        foreach (explode("\n", $text) as $line) {
            // Sentences end at . ! ? followed by a space; list markers stay with their line.
            $sentences = preg_split('/(?<=[.!?])\s+/', $line) ?: [$line];
            $kept = [];
            foreach ($sentences as $sentence) {
                if (! preg_match('/' . self::REFERENCE . '/i', $sentence)) {
                    $kept[] = $sentence;
                    continue;
                }
                $words = preg_split('/[^a-z]+/', strtolower((string) preg_replace('/' . self::REFERENCE . '/i', ' ', $sentence)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
                if (count(array_diff($words, self::REFERENCE_FILLER)) <= 1) {
                    continue; // only says which pull requests carried the work
                }
                $sentence = self::removeReferences($sentence);
                if (trim($sentence, " \t-*.,;:") !== '') {
                    $kept[] = $sentence;
                }
            }
            $line = rtrim(implode(' ', $kept));
            if ($kept === [] || preg_match('/^\s*(?:[-*]|\d+\.)\s*$/', $line)) {
                continue; // a line (or list item) that held nothing but references
            }
            $lines[] = $line;
        }

        return trim((string) preg_replace("/\n{3,}/", "\n\n", implode("\n", $lines)));
    }

    /** `$text` with its references taken out, and the words that only introduced them ("merged in", "see"). */
    private static function removeReferences(string $text): string
    {
        $text = (string) preg_replace([
            '/\s*\(\s*(?:(?:see|in|via)\s+)?' . self::REFERENCE . '(?:\s*(?:,|and|&)\s*' . self::REFERENCE . ')*\s*\)/i', // "(Civ13/Civ13#1)" / "(see #1, #2)"
            // ", merged in Civ13/Civ13#1" at the end; "Merged via Civ13/Civ13#1:" at the start
            '/,?\s*\b(?:merged|landed|shipped|implemented|added|fixed|done)\s+(?:in|via|through|with|as)\s+(?:the\s+)?(?:pull\s+requests?\s+|PRs?\s+|commits?\s+)?' . self::REFERENCE . '(?:\s*(?:,|and|&)\s*' . self::REFERENCE . ')*\s*(?=[.!?]?$)/i',
            '/^(?:merged|landed|shipped|implemented|added|fixed|done)\s+(?:in|via|through|with|as)\s+(?:the\s+)?(?:pull\s+requests?\s+|PRs?\s+|commits?\s+)?' . self::REFERENCE . '(?:\s*(?:,|and|&)\s*' . self::REFERENCE . ')*\s*[:,-]\s*/i',
            '/,?\s*\b(?:in|via|through|with|from|see)\s+(?:the\s+)?(?:pull\s+requests?\s+|PRs?\s+|commits?\s+)?' . self::REFERENCE . '(?:\s*(?:,|and|&)\s*' . self::REFERENCE . ')*/i',
            '/\s*' . self::REFERENCE . '/i',
        ], '', $text);
        $text = (string) preg_replace(['/\s+([,.;:!?])/', '/\(\s*\)/', '/ {2,}/'], ['$1', '', ' '], $text);
        // "Merged via …: smoother rides" loses its opening, so the rest now starts the sentence.
        $text = (string) preg_replace_callback('/^(\s*)(\p{Ll})/u', static fn(array $m): string => $m[1] . mb_strtoupper($m[2]), $text);

        return $text;
    }

    /**
     * Discord-flavoured markdown, in the same shape {@see fromMarkdown()} reads:
     * used for previews and to hand a draft back to the model for revision.
     */
    public function toMarkdown(): string
    {
        $parts = ["# {$this->headline}"];
        if ($this->intro !== '') {
            $parts[] = $this->intro;
        }
        foreach ($this->sections as $section) {
            $parts[] = ($section['title'] !== '' ? "## {$section['title']}\n" : '') . $section['body'];
        }
        if ($this->signoff !== '') {
            $parts[] = "— {$this->signoff}";
        }

        return implode("\n\n", $parts);
    }

    private static function clean(mixed $text, bool $multiline = false): string
    {
        if (! is_string($text)) {
            return '';
        }
        $text = (string) preg_replace($multiline ? '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/' : '/[\x00-\x1F\x7F]+/', '', $text);
        // Never let the model ping a whole server.
        $text = str_ireplace(['@everyone', '@here'], ["@\u{200B}everyone", "@\u{200B}here"], $text);
        $text = $multiline ? (string) preg_replace("/\n{3,}/", "\n\n", $text) : (string) preg_replace('/\s+/', ' ', $text);

        return trim($text);
    }
}
