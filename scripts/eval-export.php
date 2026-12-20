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
 * Turns the editions the bot has stored (var/state.json keeps about 30 days,
 * with the activity each was written from and the edits you asked for) into
 * evaluation cases under var/eval/cases, which eval-run.php then picks up.
 *
 *   php scripts/eval-export.php [--state=var/state.json] [--out=var/eval/cases]
 *
 * var/ is gitignored: real activity stays on your machine.
 */

use Newsletter\Eval\EvalCase;

require dirname(__DIR__) . '/vendor/autoload.php';

$options = getopt('', ['state:', 'out:']);
$state = (string) ($options['state'] ?? dirname(__DIR__) . '/var/state.json');
$out = (string) ($options['out'] ?? dirname(__DIR__) . '/var/eval/cases');
if (! is_file($state)) {
    fwrite(STDERR, "No bot state at {$state}.\n");
    exit(2);
}

$cases = EvalCase::fromState(json_decode((string) file_get_contents($state), true, 512, JSON_THROW_ON_ERROR));
if (! is_dir($out) && ! @mkdir($out, 0o775, true) && ! is_dir($out)) {
    fwrite(STDERR, "Could not create {$out}.\n");
    exit(1);
}
$written = [];
foreach ($cases as $case) {
    $path = "{$out}/{$case->id}.json";
    if (@file_put_contents($path, json_encode($case->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n") === false) {
        fwrite(STDERR, "Could not write {$path}.\n");
        exit(1);
    }
    $written[] = $case;
}
$splits = array_count_values(array_map(static fn(EvalCase $c): string => $c->split(), $written));
printf("Exported %d case(s) to %s (train %d, test %d).\n", count($written), $out, $splits['train'] ?? 0, $splits['test'] ?? 0);
