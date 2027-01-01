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

use Newsletter\Window;

/**
 * Append-only JSON-lines log (`var/discord-activity.jsonl`) of what the gateway
 * saw during the day: the owner's own messages, threads and voice sessions, and
 * periodic per-server "pulse" counters for the community as a whole.
 *
 * Discord has no "what did this user do today" endpoint, so the bot records the
 * day as it happens and {@see DiscordSource} reads it back at digest time.
 *
 * @since 1.0.0
 */
final class DiscordActivityLog
{
    public function __construct(private readonly string $path) {}

    /** @param array<string, mixed> $data */
    public function record(string $type, array $data, ?\DateTimeImmutable $at = null): void
    {
        clearstatcache(true, $this->path);
        if (is_link($this->path)) {
            throw new \RuntimeException("Activity log path must not be a symlink: {$this->path}");
        }
        $dir = dirname($this->path);
        if (! is_dir($dir) && ! @mkdir($dir, 0o775, true) && ! is_dir($dir)) {
            throw new \RuntimeException("Could not create activity log directory: {$dir}");
        }
        $line = json_encode(['type' => $type, 'at' => ($at ?? new \DateTimeImmutable())->format(DATE_ATOM)] + $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($line === false) {
            return;
        }
        file_put_contents($this->path, $line . "\n", FILE_APPEND | LOCK_EX);
    }

    /**
     * Entries recorded inside `$window`, oldest first.
     *
     * @return list<array<string, mixed>>
     */
    public function between(Window $window): array
    {
        $entries = [];
        foreach ($this->lines() as $entry) {
            if (! is_string($entry['at'] ?? null)) {
                continue;
            }
            try {
                if ($window->contains(new \DateTimeImmutable($entry['at']))) {
                    $entries[] = $entry;
                }
            } catch (\Throwable) {
                continue;
            }
        }

        return $entries;
    }

    /** Rewrites the log without entries older than `$days`. */
    public function prune(int $days = 7): void
    {
        clearstatcache(true, $this->path);
        if (is_link($this->path) || ! is_file($this->path)) {
            return;
        }
        $cutoff = new \DateTimeImmutable("-{$days} days");
        $all = iterator_to_array($this->lines(), false);
        $keep = array_values(array_filter($all, static function (array $e) use ($cutoff): bool {
            if (! is_string($e['at'] ?? null)) {
                return false;
            }
            try {
                return new \DateTimeImmutable($e['at']) >= $cutoff;
            } catch (\Throwable) {
                return false;
            }
        }));
        if (count($keep) === count($all)) {
            return;
        }
        $encoded = implode('', array_map(static function (array $e): string {
            $line = json_encode($e, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);

            return $line === false ? '' : $line . "\n";
        }, $keep));
        $tmp = $this->path . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (file_put_contents($tmp, $encoded) === false) {
            @unlink($tmp);

            throw new \RuntimeException("Could not write temporary activity log: {$tmp}");
        }
        $replaced = false;
        for ($attempt = 0; $attempt < 3; $attempt++) {
            if (@rename($tmp, $this->path)) {
                $replaced = true;
                break;
            }
            usleep(15_000);
        }
        if (! $replaced) {
            @unlink($tmp);

            throw new \RuntimeException("Could not replace activity log: {$this->path}");
        }
    }

    /** @return \Generator<int, array<string, mixed>> */
    private function lines(): \Generator
    {
        if (! is_file($this->path)) {
            return;
        }
        $handle = @fopen($this->path, 'rb');
        if ($handle === false) {
            return;
        }
        try {
            while (($line = fgets($handle)) !== false) {
                $line = trim($line);
                if ($line === '') {
                    continue;
                }
                $entry = json_decode($line, true);
                if (is_array($entry)) {
                    yield $entry;
                }
            }
        } finally {
            fclose($handle);
        }
    }
}
