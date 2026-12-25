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

namespace Tests;

use Newsletter\Bot\Renderer;
use Newsletter\Draft;
use Newsletter\Env;
use Newsletter\Http\JsonClient;
use Newsletter\Sources\DiscordActivityLog;
use Newsletter\Sources\GitHubSource;
use Newsletter\Sources\LocalContextFile;
use Newsletter\StateStore;
use Newsletter\TelegramPublisher;
use Newsletter\Window;

final class AuditRegressionTest extends TestCase
{
    public function testEnvLoadRespectsExistingProcessEnvEvenWithoutSuperglobalEntry(): void
    {
        $key = 'NEWSLETTER_TEST_ENV_' . bin2hex(random_bytes(4));
        $envFile = self::tempFile('env');
        file_put_contents($envFile, "{$key}=from-file\n");

        putenv("{$key}=from-process");
        unset($_ENV[$key]);
        try {
            Env::load($envFile);
            $this->assertSame('from-process', Env::string($key));
        } finally {
            putenv($key);
            @unlink($envFile);
        }
    }

    public function testStateStoreToleratesCorruptEntriesAndRefusesSymlink(): void
    {
        $path = self::tempFile('state');
        file_put_contents($path, json_encode([
            'editions' => [
                'corrupt' => 'not-an-array',
                'bad-date' => ['status' => StateStore::STATUS_POSTED, 'window' => ['end' => 'not-a-date']],
                'valid' => ['status' => StateStore::STATUS_POSTED, 'created_at' => date(DATE_ATOM), 'window' => ['end' => '2026-12-20T00:00:00+00:00']],
            ],
        ]));

        $state = new StateStore($path);
        $this->assertSame('2026-12-20T00:00:00+00:00', $state->publishedWindowEnd()?->format(DATE_ATOM));
        $state->pruneEditions(30);
        $this->assertNull($state->get('editions.corrupt'));
        $this->assertNotNull($state->get('editions.valid'));

        $link = self::tempFile('state-link');
        if (@symlink($path, $link)) {
            $linked = new StateStore($link);
            $this->expectException(\RuntimeException::class);
            $linked->set('x', 1);
        }
        @unlink($path);
        @unlink($link);
    }

    public function testDiscordActivityLogSkipsMalformedTimestamps(): void
    {
        $path = self::tempFile('activity');
        $validAt = '2026-12-20T12:00:00+00:00';
        file_put_contents($path, implode("\n", [
            json_encode(['type' => 'message', 'at' => 'not-a-date', 'text' => 'bad']),
            json_encode(['type' => 'message', 'at' => 12345, 'text' => 'bad-int']),
            json_encode(['type' => 'message', 'at' => $validAt, 'text' => 'good']),
        ]) . "\n");

        $log = new DiscordActivityLog($path);
        $window = new Window(new \DateTimeImmutable('2026-12-20T00:00:00+00:00'), new \DateTimeImmutable('2026-12-21T00:00:00+00:00'));
        $entries = $log->between($window);
        $this->assertCount(1, $entries);
        $this->assertSame('good', $entries[0]['text']);

        $log->prune(3650);
        @unlink($path);
    }

    public function testLocalContextFileRefusesSymlink(): void
    {
        $real = self::tempFile('ctx');
        $link = self::tempFile('ctx-link');
        file_put_contents($real, '{"version":1,"facts":[]}');
        if (! @symlink($real, $link)) {
            @unlink($real);
            $this->markTestSkipped('Symlinks are not supported in this environment.');
        }

        try {
            $this->expectException(\RuntimeException::class);
            self::settle(LocalContextFile::read($link));
        } finally {
            @unlink($link);
            @unlink($real);
        }
    }

    public function testJsonClientRedactsTelegramBotTokenSegments(): void
    {
        $redacted = JsonClient::redact('https://api.telegram.org/bot123456:ABCDEF_secret/sendMessage?token=xyz');
        $this->assertStringNotContainsString('123456:ABCDEF_secret', $redacted);
        $this->assertStringNotContainsString('xyz', $redacted);
        $this->assertSame('https://api.telegram.org/bot***/sendMessage?token=***', $redacted);
    }

    public function testGitHubReleaseEventWithoutNameKeyAndBadTimestamps(): void
    {
        $window = new Window(new \DateTimeImmutable('2026-12-20T00:00:00Z'), new \DateTimeImmutable('2026-12-21T00:00:00Z'));
        $source = new GitHubSource(self::fakeHttp([]), 'alice');
        $report = $source->report($window, [
            [
                'type' => 'ReleaseEvent',
                'public' => true,
                'created_at' => '2026-12-20T10:00:00Z',
                'repo' => ['name' => 'org/repo'],
                'payload' => ['action' => 'published', 'release' => ['tag_name' => 'v1.2.3']],
            ],
            [
                'type' => 'PushEvent',
                'public' => true,
                'created_at' => 'not-a-timestamp',
                'repo' => ['name' => 'org/repo'],
                'payload' => [],
            ],
        ], []);

        $this->assertSame(['[org/repo] published release v1.2.3'], $report->highlights);
    }

    public function testRendererApprovalToleratesMissingHistory(): void
    {
        $window = new Window(new \DateTimeImmutable('2026-12-20T00:00:00Z'), new \DateTimeImmutable('2026-12-21T00:00:00Z'));
        $messages = Renderer::approval([
            'key' => '2026-12-20',
            'revision' => 1,
            'draft' => ['headline' => 'H', 'intro' => 'I', 'sections' => [], 'signoff' => ''],
        ], $window);

        $this->assertNotEmpty($messages);
    }

    public function testTelegramPreventsHrefAttributeBreakoutAndCapsEscapedLines(): void
    {
        $window = new Window(new \DateTimeImmutable('2026-12-20T00:00:00Z'), new \DateTimeImmutable('2026-12-21T00:00:00Z'));
        $draft = new Draft('Title', 'See [link](https://example.com/"onclick="evil)', [], '');
        $html = TelegramPublisher::html($draft, $window);
        $this->assertStringNotContainsString('<a href="https://example.com/"onclick="', $html);

        $longAmp = str_repeat('&amp;', 1000);
        $parts = TelegramPublisher::split($longAmp);
        $this->assertGreaterThan(1, count($parts));
        foreach ($parts as $part) {
            $this->assertLessThanOrEqual(TelegramPublisher::MAX_MESSAGE, mb_strlen($part));
        }
    }
}
