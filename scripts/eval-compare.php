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
 * Compares a candidate run with a baseline run of the same cases and seeds, and
 * says whether to keep the change:
 *
 *   php scripts/eval-compare.php var/eval/baseline.json var/eval/candidate.json
 *
 * Keep only when train and test both improve beyond noise; revert when only
 * train improves (overfitting) or when either gets worse.
 */

use Newsletter\Eval\Runner;

require dirname(__DIR__) . '/vendor/autoload.php';

if ($argc < 3) {
    fwrite(STDERR, "Usage: php scripts/eval-compare.php BASELINE.json CANDIDATE.json\n");
    exit(2);
}
[$baseline, $candidate] = array_map(static fn(string $f): array => json_decode((string) file_get_contents($f), true, 512, JSON_THROW_ON_ERROR), [$argv[1], $argv[2]]);
$result = Runner::compare($baseline['results'], $candidate['results']);

printf("%s (%s) -> %s (%s)\n", $baseline['label'], $baseline['model'], $candidate['label'], $candidate['model']);
foreach ($result['splits'] as $split => $s) {
    printf("%-5s n=%d  delta %+.3f  (95%% CI ± %.3f)\n", $split, $s['n'], $s['delta'], $s['ci95']);
}
foreach (['train', 'test', 'all'] as $split) {
    if (! isset($baseline['summary'][$split], $candidate['summary'][$split])) {
        continue;
    }
    $changes = [];
    foreach ($candidate['summary'][$split]['checks'] as $name => $score) {
        $delta = $score - ($baseline['summary'][$split]['checks'][$name] ?? 0);
        if (abs($delta) >= 0.0001) {
            $changes[] = sprintf('%s %+.2f', $name, $delta);
        }
    }
    printf("%-5s checks: %s\n", $split, $changes === [] ? 'no change' : implode(', ', $changes));
}
printf("Verdict: %s (%s)\n", strtoupper($result['verdict']), $result['reason']);
exit($result['verdict'] === 'keep' ? 0 : 1);
