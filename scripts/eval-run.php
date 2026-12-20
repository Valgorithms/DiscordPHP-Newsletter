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

/*
 * Writes every evaluation case with the local model and scores each edition.
 *
 *   php scripts/eval-run.php --url=http://localhost:11434 --model=civ13-help-qwen3-8b --label=baseline
 *
 * Options: --cases=DIR (repeatable; default eval/cases, plus var/eval/cases when present),
 * --repeats=N (default 1; repeat n samples with seed n), --split=train|test|all, --only=ID,ID,
 * --words=N, --num-ctx=N (keep Player Help's 16384), --timeout=SECONDS, --author=NAME,
 * --output=FILE (default var/eval/LABEL.json). Never loads .env, bot state or publishers.
 * See eval/README.md for the hill-climbing procedure.
 */

use Newsletter\Eval\EvalCase;
use Newsletter\Eval\Grader;
use Newsletter\Eval\Runner;
use Newsletter\Llm\OllamaClient;
use Newsletter\Services;
use Newsletter\Writer;
use React\EventLoop\Loop;

require dirname(__DIR__) . '/vendor/autoload.php';

$options = getopt('', ['url:', 'model:', 'cases:', 'repeats:', 'split:', 'only:', 'words:', 'num-ctx:', 'timeout:', 'author:', 'label:', 'output:']);
$url = (string) ($options['url'] ?? '');
$model = (string) ($options['model'] ?? '');
$host = trim((string) (parse_url($url, PHP_URL_HOST) ?? ''), '[]');
$isIp = filter_var($host, FILTER_VALIDATE_IP) !== false;
// Loopback, a private IPv4 address (checked as an address, so "10.gpu.example.org" is not one),
// or a single-label LAN name such as X16. Real cases are sent to this host.
$local = in_array($host, ['localhost', '127.0.0.1', '::1'], true)
    || ($isIp && filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false && preg_match('/^(10\.|192\.168\.|172\.(1[6-9]|2\d|3[01])\.)/', $host))
    || (! $isIp && $host !== '' && ! str_contains($host, '.'));
if ($model === '' || $url === '' || ! $local) {
    fwrite(STDERR, "Usage: php scripts/eval-run.php --url=http://localhost:11434 --model=MODEL [--label=NAME] [--repeats=N] [--split=train|test|all]\nOnly a local or private-network Ollama is allowed: the newsletter is written by your own model.\n");
    exit(2);
}
if (preg_match('#/v\d+/?$#', (string) parse_url($url, PHP_URL_PATH))) {
    fwrite(STDERR, "Use Ollama's native URL (http://host:11434), not /v1: only the native API takes the seed, num_ctx and keep_alive the evaluation relies on.\n");
    exit(2);
}

$dirs = isset($options['cases']) ? (array) $options['cases'] : array_filter([dirname(__DIR__) . '/eval/cases', dirname(__DIR__) . '/var/eval/cases'], 'is_dir');
$only = isset($options['only']) ? array_map('trim', explode(',', (string) $options['only'])) : [];
$split = (string) ($options['split'] ?? 'all');
$cases = [];
foreach ($dirs as $dir) {
    foreach (glob(rtrim((string) $dir, '/\\') . '/*.json') ?: [] as $file) {
        $case = EvalCase::fromArray(json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR));
        if (($only === [] || in_array($case->id, $only, true)) && ($split === 'all' || $case->split() === $split)) {
            $cases[] = $case;
        }
    }
}
if ($cases === []) {
    fwrite(STDERR, "No cases found.\n");
    exit(2);
}

$repeats = max(1, (int) ($options['repeats'] ?? 1));
$words = (int) ($options['words'] ?? Writer::WORDS);
$numCtx = (int) ($options['num-ctx'] ?? Services::NUM_CTX);
$timeout = (float) ($options['timeout'] ?? 900);
$author = (string) ($options['author'] ?? 'Valithor');
$label = (string) ($options['label'] ?? date('Ymd-His'));
$output = (string) ($options['output'] ?? dirname(__DIR__) . "/var/eval/{$label}.json");
$loop = Loop::get();

$writerFor = static fn(int $seed): Writer => new Writer(
    new OllamaClient($url, $model, null, $timeout, $numCtx, $loop, false, Services::KEEP_ALIVE, $seed),
    $author,
    'first',
    '',
    $words,
);
$started = microtime(true);
$runner = new Runner($writerFor, new Grader(), $words, static function (string $what) use ($started): void {
    fwrite(STDERR, sprintf("[%6.1f min] writing %s\n", (microtime(true) - $started) / 60, $what));
});

fwrite(STDERR, count($cases) . " case(s) x {$repeats} repeat(s) with {$model} at {$url}\n");
$exit = 0;
$runner->run($cases, $repeats)->then(function (array $results) use ($output, $label, $model, $url, $repeats, $words, $numCtx, $started): void {
    $git = trim((string) @shell_exec('git -C ' . escapeshellarg(dirname(__DIR__)) . ' rev-parse --short HEAD 2>' . (DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null')));
    $report = [
        'label' => $label,
        'model' => $model,
        'url' => $url,
        'git' => $git,
        'writer_sha1' => sha1_file(dirname(__DIR__) . '/src/Newsletter/Writer.php'),
        'repeats' => $repeats,
        'words' => $words,
        'num_ctx' => $numCtx,
        'finished_at' => date(DATE_ATOM),
        'minutes' => round((microtime(true) - $started) / 60, 1),
        'summary' => Runner::summarize($results),
        'results' => $results,
    ];
    if (! is_dir(dirname($output)) && ! @mkdir(dirname($output), 0o775, true) && ! is_dir(dirname($output))) {
        throw new RuntimeException('Could not create ' . dirname($output));
    }
    if (@file_put_contents($output, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n") === false) {
        throw new RuntimeException("Could not save the report to {$output}");
    }

    foreach ($results as $r) {
        printf("%-24s seed %d %-5s %.3f  %s\n", $r['case'], $r['seed'], $r['split'], $r['score'], implode('; ', array_map(
            static fn(string $name, array $c): string => "{$name} {$c['score']}",
            array_keys(array_filter($r['checks'], static fn(array $c): bool => $c['score'] < 1)),
            array_filter($r['checks'], static fn(array $c): bool => $c['score'] < 1),
        )) ?: 'all checks pass');
    }
    foreach ($report['summary'] as $split => $s) {
        printf("%-5s n=%d mean %.3f ± %.3f (stderr)\n", $split, $s['n'], $s['mean'], $s['stderr']);
    }
    printf("Saved %s (%.1f min)\n", $output, $report['minutes']);
})->then(null, function (Throwable $e) use (&$exit): void {
    // Also catches a failure inside the callback above, such as an unwritable report.
    fwrite(STDERR, "Evaluation failed: {$e->getMessage()}\n");
    $exit = 1;
});
$loop->run();
exit($exit);
