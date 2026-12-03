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
        $text = trim((string) preg_replace('/^```\w*\n|\n```$/', '', $text));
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

        // The sign-off: a last line starting with a dash, e.g. "— See you tomorrow".
        $signoff = '';
        while ($lines && in_array(trim((string) end($lines)), ['', '---', '***'], true)) {
            array_pop($lines);
        }
        if ($lines && preg_match('/^\s*(?:—|–|--)\s*(.+)$/u', (string) end($lines), $m)) {
            $signoff = $m[1];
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
                $current = ['title' => trim($m[1], " *"), 'body' => ''];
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

    /** A pull request or issue number: `owner/repo#123`, `PR #123`, `pull request 123`, or a bare `#123`. */
    private const REFERENCE = '(?:\b[\w.-]+\/[\w.-]+#\d+\b|\b(?:PRs?|pull requests?|issues?)\s*#?\d+\b|(?<![\w&\/])#\d{2,}\b)';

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
            '/,?\s*\b(?:merged|landed|shipped|implemented|added|fixed|done)\s+(?:in|via|through|with|as)\s+(?:the\s+)?(?:pull\s+requests?\s+|PRs?\s+)?' . self::REFERENCE . '(?:\s*(?:,|and|&)\s*' . self::REFERENCE . ')*\s*(?=[.!?]?$)/i',
            '/^(?:merged|landed|shipped|implemented|added|fixed|done)\s+(?:in|via|through|with|as)\s+(?:the\s+)?(?:pull\s+requests?\s+|PRs?\s+)?' . self::REFERENCE . '(?:\s*(?:,|and|&)\s*' . self::REFERENCE . ')*\s*[:,-]\s*/i',
            '/,?\s*\b(?:in|via|through|with|from|see)\s+(?:the\s+)?(?:pull\s+requests?\s+|PRs?\s+)?' . self::REFERENCE . '(?:\s*(?:,|and|&)\s*' . self::REFERENCE . ')*/i',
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
        // Never let the model ping a whole server.
        $text = str_ireplace(['@everyone', '@here'], ["@\u{200B}everyone", "@\u{200B}here"], $text);
        $text = $multiline ? (string) preg_replace("/\n{3,}/", "\n\n", $text) : (string) preg_replace('/\s+/', ' ', $text);

        return trim($text);
    }
}
