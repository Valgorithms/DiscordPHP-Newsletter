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

namespace Newsletter\Bot;

use Discord\Builders\Components\ActionRow;
use Discord\Builders\Components\Button;
use Discord\Builders\Components\Container;
use Discord\Builders\Components\Separator;
use Discord\Builders\Components\TextDisplay;
use Discord\Builders\MessageBuilder;
use Discord\Parts\Channel\Message\AllowedMentions;
use Newsletter\Draft;
use Newsletter\Window;

/**
 * Turns drafts into Components V2 messages: the public newsletter, and the
 * approval request DM'd to the owner (the same newsletter plus status text and
 * Approve / Request edits / Skip buttons).
 *
 * A V2 message allows at most 4000 characters of text across all its text
 * displays, so a longer newsletter is split into parts at section (then
 * paragraph) boundaries, each its own message labelled "Part 2 of 3". Only
 * past {@see MAX_PARTS} is anything trimmed, longest section first.
 *
 * @since 1.0.0
 */
final class Renderer
{
    /** Discord's cap on text across a Components V2 message, less some headroom. */
    public const TEXT_BUDGET = 3900;

    /** Most messages one edition is split into. */
    public const MAX_PARTS = 5;

    /** Room kept in each part for its footer ("-# Daily recap · … · Part 2 of 3"). */
    private const FOOTER_ROOM = 120;

    /** Prefix of every button custom id this bot owns: `newsletter:{action}:{key}:{revision}`. */
    public const PREFIX = 'newsletter';

    /** Accent colour of the newsletter card. */
    private const ACCENT = 0x5865F2;

    /**
     * The newsletter as it is posted in the guild channel: one message per part.
     *
     * @return list<MessageBuilder>
     */
    public static function newsletter(Draft $draft, Window $window): array
    {
        return array_map(
            static fn(array $blocks): MessageBuilder => self::builder()->addComponent(self::container($blocks)),
            self::parts($draft, "-# Daily recap · {$window->label()}"),
        );
    }

    /**
     * The approval request for a stored edition: the newsletter exactly as it
     * would be posted, part by part, with the status text above it and the
     * Approve / Request edits / Skip buttons under the last part.
     *
     * @param array<string, mixed> $edition
     * @param list<string>         $sites   Repositories an approval also publishes to.
     *
     * @return list<MessageBuilder>
     */
    public static function approval(array $edition, Window $window, array $sites = []): array
    {
        $draft = Draft::fromArray($edition['draft']);
        $revision = (int) $edition['revision'];
        $parts = self::parts($draft, "-# Daily recap · {$window->label()}");

        $header = "📰 **Newsletter draft for {$window->label()}** · revision {$revision}\n"
            . 'Reply to this message with any edits you want (in plain words), or use the buttons.';
        if (count($parts) > 1) {
            $header .= "\n-# This edition is posted in " . count($parts) . ' parts; the buttons are under the last one.';
        }
        if (! empty($edition['fallback'])) {
            $header .= "\n⚠️ **Your local model couldn't write this one**, so this is the raw activity list, not the newsletter. Reason: "
                . mb_substr((string) $edition['fallback'], 0, 200) . "\nSend `!rewrite` to have the model try again from the same activity.";
        }
        if ($sites) {
            $header .= "\n-# Approving also publishes it to " . implode(', ', $sites) . '.';
        }
        foreach ((array) ($edition['reports'] ?? []) as $report) {
            foreach ((array) ($report['errors'] ?? []) as $error) {
                $header .= "\n-# ⚠️ {$report['source']}: " . mb_substr((string) $error, 0, 180);
            }
        }
        $history = (array) ($edition['history'] ?? []);
        if ($last = end($history)) {
            $header .= "\n-# Last edit request: " . mb_substr((string) $last['instructions'], 0, 200);
        }
        $header = mb_substr($header, 0, self::TEXT_BUDGET);

        $key = (string) $edition['key'];
        $id = static fn(string $action): string => self::PREFIX . ":{$action}:{$key}:{$revision}";

        $messages = [];
        $first = self::builder()->addComponent(TextDisplay::new($header));
        if (mb_strlen($header) + array_sum(array_map('mb_strlen', $parts[0])) > self::TEXT_BUDGET) {
            $messages[] = $first; // the status text goes on its own, so every part is shown as it will be posted
            $first = self::builder();
        }
        foreach ($parts as $i => $blocks) {
            $message = $i === 0 ? $first : self::builder();
            $messages[] = $message->addComponent(self::container($blocks));
        }
        $messages[count($messages) - 1]->addComponent(ActionRow::new()
            ->addComponent(Button::success($id('approve'))->setLabel('Approve & post')->setEmoji('✅'))
            ->addComponent(Button::primary($id('edit'))->setLabel('Request edits')->setEmoji('✏️'))
            ->addComponent(Button::danger($id('reject'))->setLabel('Skip this one')->setEmoji('🗑️')));

        return $messages;
    }

    /**
     * The draft's text blocks split into messages that each fit `$budget`:
     * whole sections where they fit, paragraphs where one does not. The
     * headline opens the first part, the sign-off closes the last, and every
     * part ends with `$footer` (numbered when there is more than one part).
     * Past `$maxParts`, the last part is trimmed to fit with {@see blocks()}.
     *
     * @return list<list<string>> The text blocks of each part.
     */
    public static function parts(Draft $draft, string $footer, int $budget = self::TEXT_BUDGET, int $maxParts = self::MAX_PARTS): array
    {
        $room = $budget - self::FOOTER_ROOM;
        $head = "# {$draft->headline}" . ($draft->intro !== '' ? "\n{$draft->intro}" : '');
        $pieces = [];
        foreach ([$head, ...array_map(static fn(array $s) => ($s['title'] !== '' ? "## {$s['title']}\n" : '') . $s['body'], $draft->sections)] as $block) {
            array_push($pieces, ...self::pieces($block, $room));
        }
        if ($draft->signoff !== '') {
            $pieces[] = $draft->signoff;
        }

        $parts = [[]];
        $used = 0;
        foreach ($pieces as $piece) {
            $length = mb_strlen($piece);
            if ($parts[count($parts) - 1] !== [] && $used + $length > $room) {
                $parts[] = [];
                $used = 0;
            }
            $parts[count($parts) - 1][] = $piece;
            $used += $length;
        }

        if (count($parts) > $maxParts) {
            // Too long even for $maxParts messages: fold the rest into the last part and trim it.
            $rest = array_merge(...array_slice($parts, $maxParts - 1));
            $parts = array_slice($parts, 0, $maxParts - 1);
            $signoff = $draft->signoff !== '' && end($rest) === $draft->signoff ? array_pop($rest) : '';
            $trimmed = self::blocks(new Draft('-', '', array_map(static fn(string $b) => ['title' => '', 'body' => $b], $rest), $signoff), '', $room);
            $parts[] = array_values(array_filter(array_slice($trimmed, 1), static fn(string $b): bool => trim($b) !== ''));
        }

        $count = count($parts);
        foreach ($parts as $i => $blocks) {
            $label = $count > 1 ? $footer . ' · Part ' . ($i + 1) . " of {$count}" : $footer;
            $last = count($blocks) - 1;
            // The sign-off shares the footer's block, as a single message always has.
            if ($i === $count - 1 && $draft->signoff !== '' && ($blocks[$last] ?? null) === $draft->signoff) {
                $blocks[$last] = trim($draft->signoff . "\n" . $label);
            } else {
                $blocks[] = $label;
            }
            $parts[$i] = array_values(array_filter($blocks, static fn(string $b): bool => trim($b) !== ''));
        }

        return $parts;
    }

    /**
     * Parses a custom id this renderer produced.
     *
     * @return array{action: string, key: string, revision: int}|null
     */
    public static function parseCustomId(string $customId): ?array
    {
        if (! preg_match('/^' . self::PREFIX . ':(approve|edit|reject):([\w-]+):(\d+)$/', $customId, $m)) {
            return null;
        }

        return ['action' => $m[1], 'key' => $m[2], 'revision' => (int) $m[3]];
    }

    /**
     * The text blocks of a draft, trimmed so their total fits `$budget`.
     *
     * @return list<string>
     */
    public static function blocks(Draft $draft, string $footer, int $budget): array
    {
        $head = "# {$draft->headline}" . ($draft->intro !== '' ? "\n{$draft->intro}" : '');
        $sections = array_map(static fn(array $s) => ($s['title'] !== '' ? "## {$s['title']}\n" : '') . $s['body'], $draft->sections);
        $tail = trim($draft->signoff . "\n" . $footer);

        // Takes $sections as an argument: an arrow fn would capture a stale copy.
        $total = static fn(array $sections): int => mb_strlen($head) + array_sum(array_map('mb_strlen', $sections)) + mb_strlen($tail);
        while ($total($sections) > $budget && $sections) {
            $lengths = array_map('mb_strlen', $sections);
            arsort($lengths);
            $longest = array_key_first($lengths);
            $over = $total($sections) - $budget;
            $keep = max(80, $lengths[$longest] - $over - 1);
            if ($keep >= $lengths[$longest]) {
                array_splice($sections, $longest, 1); // every section is already minimal
                continue;
            }
            $sections[$longest] = rtrim(mb_substr($sections[$longest], 0, $keep)) . '…';
        }

        return array_values(array_filter([$head, ...$sections, $tail], static fn($b) => trim($b) !== ''));
    }

    /**
     * A text block cut at paragraph, then line, then character boundaries so
     * that no piece is longer than `$max`.
     *
     * @return list<string>
     */
    private static function pieces(string $block, int $max): array
    {
        if (trim($block) === '') {
            return [];
        }
        if (mb_strlen($block) <= $max) {
            return [$block];
        }
        foreach (["\n\n", "\n"] as $separator) {
            $units = explode($separator, $block);
            if (count($units) < 2) {
                continue;
            }
            $pieces = [];
            $current = '';
            foreach ($units as $unit) {
                $joined = $current === '' ? $unit : $current . $separator . $unit;
                if ($current !== '' && mb_strlen($joined) > $max) {
                    array_push($pieces, ...self::pieces($current, $max));
                    $current = $unit;
                } else {
                    $current = $joined;
                }
            }
            array_push($pieces, ...self::pieces($current, $max));

            return $pieces;
        }

        return mb_str_split($block, $max);
    }

    /**
     * One part's card: separators under the headline and above the footer.
     *
     * @param list<string> $blocks
     */
    private static function container(array $blocks): Container
    {
        $container = Container::new()->setAccentColor(self::ACCENT);
        $last = count($blocks) - 1;
        foreach ($blocks as $i => $block) {
            $container->addComponent(TextDisplay::new($block));
            if (($i === 0 && str_starts_with($block, '# ') && $last > 0) || ($i === $last - 1 && $i >= 0)) {
                $container->addComponent(Separator::new());
            }
        }

        return $container;
    }

    private static function builder(): MessageBuilder
    {
        return MessageBuilder::new()->setAllowedMentions(AllowedMentions::none());
    }
}
