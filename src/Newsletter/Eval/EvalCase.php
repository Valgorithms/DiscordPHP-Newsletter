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
use Newsletter\Sources\SourceReport;
use Newsletter\StateStore;
use Newsletter\Window;

/**
 * One evaluation input: the activity an edition was written from, the editions
 * published before it, and, for a real edition, what its owner thought of the
 * draft (requested edits, skipped or posted).
 *
 * @since 1.0.0
 */
final class EvalCase
{
    /**
     * @param list<SourceReport>         $reports
     * @param list<array<string, mixed>> $previous Published editions, newest first, as {@see \Newsletter\StateStore::publishedEditions()} returns them.
     * @param list<string>               $feedback The owner's requested edits, oldest first.
     * @param string                     $split    `train` or `test`; empty = decided by {@see split()}.
     */
    public function __construct(
        public readonly string $id,
        public readonly Window $window,
        public readonly array $reports,
        public readonly array $previous = [],
        public readonly array $feedback = [],
        public readonly string $status = '',
        public readonly string $split = '',
        public readonly string $note = '',
    ) {}

    /**
     * The case's split: its own when it names one, else about one case in three
     * goes to `test`, chosen from its id so it never moves between runs.
     */
    public function split(): string
    {
        if (in_array($this->split, ['train', 'test'], true)) {
            return $this->split;
        }

        return crc32($this->id) % 3 === 0 ? 'test' : 'train';
    }

    /** Every source line the draft may draw on, as one text. */
    public function evidence(): string
    {
        return implode("\n", array_map(static fn(SourceReport $r): string => $r->toPromptText(), $this->reports));
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(
            (string) $data['id'],
            Window::fromArray((array) $data['window']),
            array_map(static fn(array $r): SourceReport => SourceReport::fromArray($r), array_values((array) ($data['reports'] ?? []))),
            array_values((array) ($data['previous'] ?? [])),
            array_values(array_map('strval', (array) ($data['feedback'] ?? []))),
            (string) ($data['status'] ?? ''),
            (string) ($data['split'] ?? ''),
            (string) ($data['note'] ?? ''),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return array_filter([
            'id' => $this->id,
            'note' => $this->note,
            'split' => $this->split,
            'status' => $this->status,
            'window' => $this->window->toArray(),
            'reports' => array_map(static fn(SourceReport $r): array => $r->toArray(), $this->reports),
            'previous' => $this->previous,
            'feedback' => $this->feedback,
        ], static fn($v): bool => $v !== '' && $v !== []);
    }

    /**
     * Cases from the bot's state: every stored edition that kept its source
     * reports, with the editions published before it and the owner's verdict.
     *
     * @param array<string, mixed> $state Decoded `var/state.json`.
     *
     * @return list<self>
     */
    public static function fromState(array $state, int $history = 5): array
    {
        // What StateStore::publishedEditions() gives the writer: posted editions rebuilt from `editions`
        // (for those posted before the `published` archive existed), overlaid by the archive.
        $published = [];
        foreach ((array) ($state['editions'] ?? []) as $edition) {
            if (is_array($edition) && ($edition['status'] ?? null) === StateStore::STATUS_POSTED && isset($edition['key'], $edition['draft'])) {
                try {
                    $markdown = Draft::fromArray((array) $edition['draft'])->toMarkdown();
                } catch (\InvalidArgumentException) {
                    continue;
                }
                $published[$edition['key']] = [
                    'key' => (string) $edition['key'],
                    'date' => (string) $edition['key'],
                    'markdown' => $markdown,
                    'posted_at' => (string) ($edition['posted_at'] ?? $edition['updated_at'] ?? $edition['created_at'] ?? ''),
                ];
            }
        }
        foreach ((array) ($state['published'] ?? []) as $entry) {
            if (is_array($entry) && isset($entry['key'])) {
                $published[$entry['key']] = $entry;
            }
        }

        $cases = [];
        foreach ((array) ($state['editions'] ?? []) as $edition) {
            if (! is_array($edition) || empty($edition['reports']) || ! isset($edition['key'], $edition['window'])) {
                continue;
            }
            $before = array_filter($published, static fn(array $p): bool => (string) ($p['posted_at'] ?? '') < (string) ($edition['created_at'] ?? '') && $p['key'] !== $edition['key']);
            usort($before, static fn(array $a, array $b): int => strcmp((string) ($b['posted_at'] ?? ''), (string) ($a['posted_at'] ?? '')));
            $cases[] = self::fromArray([
                'id' => (string) $edition['key'],
                'status' => (string) ($edition['status'] ?? ''),
                'window' => $edition['window'],
                'reports' => $edition['reports'],
                'previous' => array_slice($before, 0, $history),
                'feedback' => array_values(array_filter(array_map(static fn($h) => is_array($h) ? (string) ($h['instructions'] ?? '') : '', (array) ($edition['history'] ?? [])))),
            ]);
        }

        return $cases;
    }
}
