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

use Newsletter\StateStore;

/**
 * Steam only reports lifetime playtime, so a day's playtime is the difference
 * between two snapshots. This keeps those snapshots in the {@see StateStore}.
 *
 * It is deliberately its own class: an always-on collector (for example a
 * Cloudflare Worker cron writing to KV) can feed the same shape of data while
 * the bot's machine is off, without {@see SteamSource} changing.
 *
 * Public callers see each snapshot as `['at' => ATOM time, 'games' => [appid => [minutes, name]]]`.
 * On disk, game titles live once in `steam.catalog` and snapshots are stored as
 * a compact keyframe (`p`) followed by sparse per-hour deltas (`d` / `r`),
 * keeping 14 days of hourly snapshots for large libraries under a few hundred KB
 * while still reading legacy full-map snapshots transparently.
 *
 * @since 1.0.0
 */
final class SteamSnapshots
{
    private const KEY = 'steam.snapshots';
    private const CATALOG_KEY = 'steam.catalog';

    /** @var list<array{at: string, ts: int, playtime: array<string, int>}>|null */
    private ?array $timelineCache = null;

    /** @var array<string, string>|null */
    private ?array $catalogCache = null;

    private mixed $rawRef = null;

    public function __construct(private readonly StateStore $state, private readonly int $keepDays = 14) {}

    /** @param array<int|string, array{0: int, 1: string}> $games */
    public function record(\DateTimeImmutable $at, array $games): void
    {
        [$timeline, $catalog] = $this->decoded();
        $cutoffTs = $at->modify("-{$this->keepDays} days")->getTimestamp();
        $atAtom = $at->format(DATE_ATOM);
        $atTs = $at->getTimestamp();

        $playtime = [];
        foreach ($games as $appid => $entry) {
            $id = (string) $appid;
            $playtime[$id] = (int) ($entry[0] ?? 0);
            if (isset($entry[1]) && (string) $entry[1] !== '') {
                $catalog[$id] = (string) $entry[1];
            } elseif (! isset($catalog[$id])) {
                $catalog[$id] = "App {$id}";
            }
        }

        $kept = [];
        foreach ($timeline as $item) {
            if ($item['ts'] >= $cutoffTs && $item['at'] !== $atAtom) {
                $kept[] = $item;
            }
        }
        $kept[] = ['at' => $atAtom, 'ts' => $atTs, 'playtime' => $playtime];
        usort($kept, static fn(array $a, array $b): int => $a['ts'] <=> $b['ts'] ?: strcmp($a['at'], $b['at']));

        $this->persist($kept, $catalog);
    }

    /**
     * Rewrites legacy full-game snapshots into the deduplicated catalog + delta
     * format without losing any baseline data. Returns true when state changed.
     */
    public function compact(): bool
    {
        $raw = (array) $this->state->get(self::KEY, []);
        $hasLegacy = false;
        foreach ($raw as $entry) {
            if (is_array($entry) && isset($entry['games'])) {
                $hasLegacy = true;
                break;
            }
        }
        if (! $hasLegacy) {
            return false;
        }

        [$timeline, $catalog] = $this->decoded();
        $this->persist($timeline, $catalog);

        return true;
    }

    /**
     * The newest snapshot taken at or before `$time`.
     *
     * @return array{at: string, games: array<int|string, array{0: int, 1: string}>}|null
     */
    public function atOrBefore(\DateTimeImmutable $time): ?array
    {
        [$timeline, $catalog] = $this->decoded();
        $target = $time->getTimestamp();
        $found = null;
        foreach ($timeline as $snapshot) {
            if ($snapshot['ts'] <= $target) {
                $found = $snapshot;
            }
        }

        return $found !== null ? ['at' => $found['at'], 'games' => self::hydrate($found['playtime'], $catalog)] : null;
    }

    /**
     * The oldest snapshot taken at or after `$time` (and before `$until`).
     *
     * @return array{at: string, games: array<int|string, array{0: int, 1: string}>}|null
     */
    public function firstBetween(\DateTimeImmutable $time, \DateTimeImmutable $until): ?array
    {
        [$timeline, $catalog] = $this->decoded();
        $from = $time->getTimestamp();
        $to = $until->getTimestamp();
        foreach ($timeline as $snapshot) {
            if ($snapshot['ts'] >= $from && $snapshot['ts'] < $to) {
                return ['at' => $snapshot['at'], 'games' => self::hydrate($snapshot['playtime'], $catalog)];
            }
        }

        return null;
    }

    /**
     * @param list<array{at: string, ts: int, playtime: array<string, int>}> $timeline
     * @param array<string, string>                                          $catalog
     */
    private function persist(array $timeline, array $catalog): void
    {
        $activeIds = [];
        $encoded = [];
        $prev = null;

        foreach ($timeline as $i => $item) {
            $playtime = $item['playtime'];
            foreach ($playtime as $id => $_) {
                $activeIds[(string) $id] = true;
            }
            if ($i === 0 || $prev === null) {
                $encoded[] = ['at' => $item['at'], 'p' => self::packPlaytime($playtime)];
            } else {
                $delta = [];
                foreach ($playtime as $id => $minutes) {
                    $idStr = (string) $id;
                    if (! array_key_exists($idStr, $prev) || $prev[$idStr] !== $minutes) {
                        $delta[$idStr] = $minutes;
                    }
                }
                $removed = [];
                foreach ($prev as $id => $_) {
                    $idStr = (string) $id;
                    if (! array_key_exists($idStr, $playtime)) {
                        $removed[] = rawurlencode($idStr);
                    }
                }
                $row = ['at' => $item['at']];
                if ($delta !== []) {
                    $row['d'] = self::packPlaytime($delta);
                }
                if ($removed !== []) {
                    sort($removed, SORT_STRING);
                    $row['r'] = implode(',', $removed);
                }
                $encoded[] = $row;
            }
            $prev = $playtime;
        }

        $prunedCatalog = array_intersect_key($catalog, $activeIds);
        ksort($prunedCatalog, SORT_NATURAL);

        $steam = (array) $this->state->get('steam', []);
        $steam['catalog'] = $prunedCatalog;
        $steam['snapshots'] = $encoded;
        $this->state->set('steam', $steam);

        $this->timelineCache = $timeline;
        $this->catalogCache = $prunedCatalog;
        $this->rawRef = $encoded;
    }

    /**
     * @return array{0: list<array{at: string, ts: int, playtime: array<string, int>}>, 1: array<string, string>}
     */
    private function decoded(): array
    {
        $raw = $this->state->get(self::KEY, []);
        if ($this->timelineCache !== null && $this->catalogCache !== null && $this->rawRef === $raw) {
            return [$this->timelineCache, $this->catalogCache];
        }

        $catalog = [];
        foreach ((array) $this->state->get(self::CATALOG_KEY, []) as $id => $name) {
            if (is_string($name) && $name !== '') {
                $catalog[(string) $id] = $name;
            }
        }

        $timeline = [];
        $current = [];
        foreach ((array) $raw as $entry) {
            if (! is_array($entry) || ! is_string($entry['at'] ?? null)) {
                continue;
            }
            try {
                $ts = new \DateTimeImmutable($entry['at'])->getTimestamp();
            } catch (\Throwable) {
                continue;
            }

            if (isset($entry['games']) && is_array($entry['games'])) {
                $playtime = [];
                foreach ($entry['games'] as $appid => $game) {
                    if (! is_array($game)) {
                        continue;
                    }
                    $id = (string) $appid;
                    $playtime[$id] = (int) ($game[0] ?? 0);
                    if (isset($game[1]) && (string) $game[1] !== '') {
                        $catalog[$id] = (string) $game[1];
                    }
                }
                $current = $playtime;
            } elseif (isset($entry['p']) && is_string($entry['p'])) {
                $current = self::unpackPlaytime($entry['p']);
            } else {
                // Copy-on-write shares $current across unchanged hourly snapshots.
                $next = $current;
                if (isset($entry['r']) && is_string($entry['r']) && $entry['r'] !== '') {
                    $encoded = str_contains($entry['r'], '%');
                    foreach (explode(',', $entry['r']) as $rem) {
                        if ($rem !== '') {
                            unset($next[$encoded ? rawurldecode($rem) : $rem]);
                        }
                    }
                }
                if (isset($entry['d']) && is_string($entry['d']) && $entry['d'] !== '') {
                    foreach (self::unpackPlaytime($entry['d']) as $id => $minutes) {
                        $next[$id] = $minutes;
                    }
                }
                $current = $next;
            }

            $timeline[] = ['at' => $entry['at'], 'ts' => $ts, 'playtime' => $current];
        }

        usort($timeline, static fn(array $a, array $b): int => $a['ts'] <=> $b['ts'] ?: strcmp($a['at'], $b['at']));

        $this->timelineCache = $timeline;
        $this->catalogCache = $catalog;
        $this->rawRef = $raw;

        return [$timeline, $catalog];
    }

    /**
     * @param array<string, int>    $playtime
     * @param array<string, string> $catalog
     *
     * @return array<string, array{0: int, 1: string}>
     */
    private static function hydrate(array $playtime, array $catalog): array
    {
        $games = [];
        foreach ($playtime as $id => $minutes) {
            $idStr = (string) $id;
            $games[$idStr] = [$minutes, $catalog[$idStr] ?? "App {$idStr}"];
        }

        return $games;
    }

    /** @param array<string, int> $playtime */
    private static function packPlaytime(array $playtime): string
    {
        if ($playtime === []) {
            return '';
        }
        ksort($playtime, SORT_NATURAL);
        $parts = [];
        foreach ($playtime as $id => $minutes) {
            $idStr = (string) $id;
            $safeId = preg_match('/^[A-Za-z0-9_-]+$/D', $idStr) === 1 ? $idStr : rawurlencode($idStr);
            $parts[] = "{$safeId}:{$minutes}";
        }

        return implode(',', $parts);
    }

    /** @return array<string, int> */
    private static function unpackPlaytime(string $packed): array
    {
        if ($packed === '') {
            return [];
        }
        $out = [];
        $encoded = str_contains($packed, '%');
        foreach (explode(',', $packed) as $pair) {
            $pos = strrpos($pair, ':');
            if ($pos === false) {
                continue;
            }
            $rawId = substr($pair, 0, $pos);
            $id = $encoded ? rawurldecode($rawId) : $rawId;
            if ($id !== '') {
                $out[$id] = (int) substr($pair, $pos + 1);
            }
        }

        return $out;
    }
}
