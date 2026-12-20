# Evaluating and improving the newsletter writer

The newsletter is written by your local Ollama model. This folder measures how well it writes, so changes to its
prompts (or a different local model) are kept only when they measurably help. The method follows
[Automating eval design and hill-climbing](https://claude.dev/blog/automating-eval-design-and-hillclimbing/), with
everything that post runs through the Claude API done locally instead:

| In the post | Here |
| --- | --- |
| The model under test | Your Ollama model (`civ13-help-qwen3-8b`), free to run |
| The grader | `src/Newsletter/Eval/Grader.php`: checks a program can make, no model needed |
| Proposing one change per round | A Claude Code session on your subscription, which bills no API credits |
| Keep or revert | `scripts/eval-compare.php`: keep only when train and test both improve beyond noise |

## What is scored

Each edition gets a weighted mean of these checks (0 to 1 each, 0 when the model could not write it):

| Check | Weight | What fails it |
| --- | --- | --- |
| `duplication` | 3 | Sentences that repeat the opening, another section, or a stock line in every section |
| `unsupported_status` | 2 | "Now live", "fully integrated", "available to all" with no release or deployment recorded |
| `open_as_done` | 2 | An open pull request written up as merged or done |
| `numbers` | 2 | A number the sources and earlier editions do not have |
| `coverage` | 2 | A project with news that the edition never mentions |
| `references` | 1 | Pull request or issue numbers (`owner/repo#123`) |
| `previous_reuse` | 1 | A sentence copying seven or more words from an earlier edition |
| `padding` | 1 | Hype or a busy-day opening, or more words than the target or the sources support |
| `headline` | 1 | "Daily recap", a roundup of names, or over 14 words |

`duplication` and `references` are scored on the model's own draft, before the bot's cleanup removes them, so the
cleanup does not hide what the model itself does. Everything else is scored on what readers would see.

## The cases

- `eval/cases/*.json`: six synthetic cases modelled on real editions, committed. Each says what it tests in `note`.
- `var/eval/cases/*.json`: your real editions, exported from the bot's state (gitignored: real activity stays on your
  machine). The bot keeps about 30 days, with the activity each edition was written from and the edits you asked for.

```
php scripts/eval-export.php
```

About one case in three is held out for `test` (chosen from its id, so it never moves); a case can also name its
`split`. Changes are made from what fails in `train` only.

## Running

On the machine that can reach your Ollama, ideally off-hours (it shares the GPU with Civ13's Player Help):

```
php scripts/eval-run.php --url=http://localhost:11434 --model=civ13-help-qwen3-8b --label=baseline --repeats=3
```

It uses the bot's own settings (`num_ctx` 16384, thinking off, `keep_alive` 30m, 1200 words) and writes each edition
exactly as the bot does: notes, writing, fact-check and cleanup. Repeat `n` samples with seed `n`, so a later run with
the same `--repeats` differs from the baseline only by what you changed. Results, with every draft, go to
`var/eval/<label>.json`.

`php scripts/eval-regrade.php var/eval/<label>.json` scores a saved run again with the current grader, without the
model: for checking the grader, or after changing it.

## Hill-climbing

1. **Baseline**, with `--repeats=3` or more. Read some drafts next to their scores: would you have scored them the
   same? If not, fix the grader and regrade before going on.
2. **Noise**: the standard error the run prints should be smaller than the smallest gain you would act on. If not,
   add repeats or cases.
3. **One change** to the writer (a prompt rule in `src/Newsletter/Writer.php`, a temperature, the model), drawn from
   what fails in `train`. Never paste a case's text into a prompt.
4. **Run** the same cases and repeats with a new label, then compare:

   ```
   php scripts/eval-compare.php var/eval/baseline.json var/eval/candidate.json
   ```

   Keep the change only on `KEEP` (train and test both improved beyond noise). On `REVERT`, undo it: train up with
   test flat means it only fits the train cases.
5. When the score stalls for two or three rounds, read every remaining failure and sort it by cause before changing
   anything: some will be grader mistakes or cases that are ambiguous.
6. Finish at the best version on `test`, and report its gain over the baseline with the confidence interval.
