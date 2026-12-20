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
use Newsletter\Writer;
use React\Promise\PromiseInterface;

use function React\Promise\resolve;

/**
 * Writes every case `$repeats` times, one after another (one GPU), and grades
 * each edition. Repeat `n` uses sampling seed `n` (when the writer factory
 * passes it on), so two runs of the same cases differ only by what changed.
 *
 * @since 1.0.0
 */
final class Runner
{
    /** @var callable(int $seed): Writer */
    private $writerFor;

    /** @var callable(string): void */
    private $progress;

    /**
     * @param callable(int $seed): Writer $writerFor A writer whose model samples with that seed.
     * @param callable(string): void|null $progress  Told what is being written, for long runs.
     */
    public function __construct(callable $writerFor, private readonly Grader $grader, private readonly int $words, ?callable $progress = null)
    {
        $this->writerFor = $writerFor;
        $this->progress = $progress ?? static fn() => null;
    }

    /**
     * @param list<EvalCase> $cases
     *
     * @return PromiseInterface<list<array<string, mixed>>> One result per case and repeat.
     */
    public function run(array $cases, int $repeats): PromiseInterface
    {
        $results = [];
        $chain = resolve(null);
        for ($seed = 1; $seed <= $repeats; $seed++) {
            foreach ($cases as $case) {
                $chain = $chain->then(function () use ($case, $seed, &$results): PromiseInterface {
                    return $this->one($case, $seed)->then(function (array $result) use (&$results): void {
                        $results[] = $result;
                    });
                });
            }
        }

        return $chain->then(function () use (&$results): array {
            return $results;
        });
    }

    /** @return PromiseInterface<array<string, mixed>> */
    public function one(EvalCase $case, int $seed): PromiseInterface
    {
        ($this->progress)("{$case->id} (seed {$seed}, {$case->split()})");
        $writer = ($this->writerFor)($seed);
        $started = microtime(true);

        return $writer->write($case->window, $case->reports, $case->previous)->then(
            function (array $written) use ($case, $seed, $writer, $started): array {
                /** @var Draft $final */
                $final = $written['draft'];
                $raw = $writer->lastRaw ?? $final;
                $graded = $this->grader->grade($case, $raw, $final, $written['fallback'], $this->words);

                return [
                    'case' => $case->id,
                    'split' => $case->split(),
                    'seed' => $seed,
                    'seconds' => round(microtime(true) - $started, 1),
                    'score' => $graded['score'],
                    'checks' => $graded['checks'],
                    'draft' => $final->toMarkdown(),
                    'raw' => $raw->toMarkdown(),
                    'fallback' => $written['fallback'],
                ];
            },
            function (\Throwable $e) use ($case, $seed, $started): array {
                return ['case' => $case->id, 'split' => $case->split(), 'seed' => $seed, 'seconds' => round(microtime(true) - $started, 1),
                    'score' => 0.0, 'checks' => ['written' => ['score' => 0.0, 'detail' => $e->getMessage()]], 'draft' => '', 'raw' => '', 'fallback' => $e->getMessage()];
            },
        );
    }

    /**
     * Mean score, its standard error and the mean of each check, per split.
     *
     * @param list<array<string, mixed>> $results
     *
     * @return array<string, array{n: int, mean: float, stderr: float, checks: array<string, float>}>
     */
    public static function summarize(array $results): array
    {
        $summary = [];
        foreach (['train', 'test', 'all'] as $split) {
            $rows = array_values(array_filter($results, static fn(array $r): bool => $split === 'all' || $r['split'] === $split));
            if ($rows === []) {
                continue;
            }
            $scores = array_map(static fn(array $r): float => (float) $r['score'], $rows);
            $checks = [];
            foreach (array_keys(Grader::WEIGHTS) as $name) {
                $values = array_map(static fn(array $r): float => (float) ($r['checks'][$name]['score'] ?? 0.0), $rows);
                $checks[$name] = round(array_sum($values) / count($values), 4);
            }
            $summary[$split] = ['n' => count($scores), 'mean' => round(self::mean($scores), 4), 'stderr' => round(self::stderr($scores), 4), 'checks' => $checks];
        }

        return $summary;
    }

    /**
     * Compares a candidate run with a baseline run of the same cases and seeds,
     * pair by pair, and applies the accept rule: keep a change only when it
     * improves both train and test beyond noise; revert when train improves but
     * test does not (overfitting), or when either drops.
     *
     * @param list<array<string, mixed>> $baseline
     * @param list<array<string, mixed>> $candidate
     *
     * @return array{splits: array<string, array{n: int, delta: float, ci95: float}>, verdict: string, reason: string}
     */
    public static function compare(array $baseline, array $candidate): array
    {
        $before = [];
        foreach ($baseline as $r) {
            $before[$r['case'] . '#' . $r['seed']] = $r;
        }
        $splits = [];
        foreach (['train', 'test'] as $split) {
            $deltas = [];
            foreach ($candidate as $r) {
                $key = $r['case'] . '#' . $r['seed'];
                if ($r['split'] === $split && isset($before[$key])) {
                    $deltas[] = (float) $r['score'] - (float) $before[$key]['score'];
                }
            }
            if ($deltas !== []) {
                $splits[$split] = ['n' => count($deltas), 'delta' => round(self::mean($deltas), 4), 'ci95' => round(1.96 * self::stderr($deltas), 4)];
            }
        }

        $up = static fn(?array $s): bool => $s !== null && $s['delta'] > $s['ci95'] && $s['delta'] > 0;
        $down = static fn(?array $s): bool => $s !== null && $s['delta'] < -$s['ci95'] && $s['delta'] < 0;
        [$train, $test] = [$splits['train'] ?? null, $splits['test'] ?? null];
        [$verdict, $reason] = match (true) {
            $down($train) || $down($test) => ['revert', 'a split got worse'],
            $up($train) && $up($test) => ['keep', 'train and test both improved beyond noise'],
            $up($train) => ['revert', 'train improved but test did not: likely overfitting'],
            default => ['revert', 'no improvement beyond noise'],
        };

        return ['splits' => $splits, 'verdict' => $verdict, 'reason' => $reason];
    }

    /** @param list<float> $values */
    private static function mean(array $values): float
    {
        return $values === [] ? 0.0 : array_sum($values) / count($values);
    }

    /** @param list<float> $values */
    private static function stderr(array $values): float
    {
        $n = count($values);
        if ($n < 2) {
            return 0.0;
        }
        $mean = self::mean($values);
        $variance = array_sum(array_map(static fn(float $v): float => ($v - $mean) ** 2, $values)) / ($n - 1);

        return sqrt($variance / $n);
    }
}
