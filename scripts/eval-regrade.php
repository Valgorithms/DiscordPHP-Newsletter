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
 * Scores a saved run again with the current grader, without asking the model
 * for anything: for checking the grader itself, or comparing runs graded by
 * different versions of it.
 *
 *   php scripts/eval-regrade.php var/eval/baseline.json [--cases=DIR]
 *
 * Rewrites the file's scores and summary in place.
 */

use Newsletter\Draft;
use Newsletter\Eval\EvalCase;
use Newsletter\Eval\Grader;
use Newsletter\Eval\Runner;

require dirname(__DIR__) . '/vendor/autoload.php';

$file = $argv[1] ?? '';
if (! is_file($file)) {
    fwrite(STDERR, "Usage: php scripts/eval-regrade.php RUN.json [--cases=DIR]\n");
    exit(2);
}
$options = getopt('', ['cases:']);
$dirs = isset($options['cases']) ? (array) $options['cases'] : array_filter([dirname(__DIR__) . '/eval/cases', dirname(__DIR__) . '/var/eval/cases'], 'is_dir');
$cases = [];
foreach ($dirs as $dir) {
    foreach (glob(rtrim((string) $dir, '/\\') . '/*.json') ?: [] as $path) {
        $case = EvalCase::fromArray(json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR));
        $cases[$case->id] = $case;
    }
}

$run = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
$grader = new Grader();
foreach ($run['results'] as &$result) {
    $case = $cases[$result['case']] ?? null;
    if ($case === null || $result['draft'] === '') {
        continue;
    }
    $graded = $grader->grade($case, Draft::fromMarkdown($result['raw'] ?: $result['draft']), Draft::fromMarkdown($result['draft']), $result['fallback'], (int) $run['words']);
    printf("%-24s seed %d  %.3f -> %.3f\n", $result['case'], $result['seed'], $result['score'], $graded['score']);
    [$result['score'], $result['checks']] = [$graded['score'], $graded['checks']];
}
unset($result);
$run['summary'] = Runner::summarize($run['results']);
$run['regraded_at'] = date(DATE_ATOM);
file_put_contents($file, json_encode($run, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n");
foreach ($run['summary'] as $split => $s) {
    printf("%-5s n=%d mean %.3f ± %.3f\n", $split, $s['n'], $s['mean'], $s['stderr']);
}
