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

use Newsletter\Llm\OllamaClient;
use Newsletter\Services;
use React\Promise\PromiseInterface;

use function React\Promise\reject;
use function React\Promise\resolve;

final class OllamaClientTest extends TestCase
{
    private static function client(callable $transport, string $model = 'gemma3:27b', string $url = 'http://localhost:11434'): OllamaClient
    {
        return new OllamaClient($url, $model, $transport);
    }

    public function testListsInstalledModelsAndMatchesTheConfiguredOne(): void
    {
        $asked = null;
        $client = self::client(static function (string $method, string $url) use (&$asked): PromiseInterface {
            $asked = "{$method} {$url}";

            return resolve(json_encode(['models' => [['name' => 'gemma3:27b'], ['name' => 'llama3:latest']]]));
        });

        $installed = self::settle($client->models());

        $this->assertSame('GET http://localhost:11434/api/tags', $asked);
        $this->assertTrue($client->hasModel($installed));
        $this->assertTrue(self::client(static fn() => resolve(''), 'llama3')->hasModel($installed), 'a tag-less name means :latest');
        $this->assertFalse(self::client(static fn() => resolve(''), 'qwen3:8b')->hasModel($installed));
    }

    public function testOpenAiCompatibleServersListModelsUnderV1(): void
    {
        $asked = null;
        $client = self::client(static function (string $method, string $url) use (&$asked): PromiseInterface {
            $asked = $url;

            return resolve(json_encode(['data' => [['id' => 'gemma3:27b']]]));
        }, url: 'http://gpu-box:11434/v1');

        $this->assertSame(['gemma3:27b'], self::settle($client->models()));
        $this->assertSame('http://gpu-box:11434/v1/models', $asked);
    }

    public function testARefusedConnectionSaysWhatToCheck(): void
    {
        $refused = static fn() => reject(new \RuntimeException('Connection to tcp://localhost:11434 failed: Last error for IPv4: … actively refused it (ECONNREFUSED)'));

        try {
            self::settle(self::client($refused)->chat([['role' => 'user', 'content' => 'hi']]));
            $this->fail('expected a rejection');
        } catch (\RuntimeException $e) {
            $this->assertStringStartsWith('Could not reach Ollama at http://localhost:11434: nothing is listening there', $e->getMessage());
            $this->assertStringContainsString('OLLAMA_URL', $e->getMessage());
        }
    }

    public function testInlineReasoningIsLeftOutOfTheReply(): void
    {
        $reply = "<think>\nThe headline should be…\n# Not the headline\n</think>\n\n# Polls land\nToday I merged polls.";
        $client = self::client(static fn() => resolve(json_encode(['message' => ['role' => 'assistant', 'content' => $reply]])));

        $this->assertSame("# Polls land\nToday I merged polls.", self::settle($client->chat([['role' => 'user', 'content' => 'hi']], null)));
        $this->assertSame('no reasoning here <think>', OllamaClient::withoutThinking('no reasoning here <think>'));
        $this->assertSame('', OllamaClient::withoutThinking('<think>cut off mid-thought'));

        $cutOff = self::client(static fn() => resolve(json_encode(['message' => ['role' => 'assistant', 'content' => '<think>cut off']])));
        $this->expectExceptionMessage('the model returned an empty reply');
        self::settle($cutOff->chat([['role' => 'user', 'content' => 'hi']], null));
    }

    public function testThinkingIsOffUnlessAskedFor(): void
    {
        foreach ([null, '', '0', 'false', 'off', 'no', 'nonsense'] as $value) {
            $this->assertFalse(Services::think($value), var_export($value, true));
        }
        foreach (['1', 'true', 'ON', ' yes '] as $value) {
            $this->assertTrue(Services::think($value), $value);
        }
        $this->assertNull(Services::think('auto'));
        $this->assertSame('civ13-help-qwen3-8b', Services::DEFAULT_MODEL);

        $sent = [];
        $client = new OllamaClient('http://localhost:11434', 'qwen3:8b', static function (string $m, string $u, array $h, string $body) use (&$sent) {
            $sent[] = json_decode($body, true);

            return resolve(json_encode(['message' => ['content' => 'ok']]));
        }, think: Services::think(null));
        self::settle($client->chat([['role' => 'user', 'content' => 'hi']], null));
        $this->assertFalse($sent[0]['think']);
    }

    public function testAsksForTheSharedModelTheWayPlayerHelpDoes(): void
    {
        $sent = [];
        $client = new OllamaClient('http://localhost:11434', Services::DEFAULT_MODEL, static function (string $m, string $u, array $h, string $body) use (&$sent) {
            $sent[] = json_decode($body, true);

            return resolve(json_encode(['message' => ['content' => 'ok']]));
        }, numCtx: Services::NUM_CTX, think: Services::think(null), keepAlive: Services::KEEP_ALIVE);
        self::settle($client->chat([['role' => 'user', 'content' => 'hi']], null));

        // Civ13's Player Help config: civ13-help-qwen3-8b, num_ctx 16384, think false, keep_alive 30m.
        $this->assertSame('civ13-help-qwen3-8b', $sent[0]['model']);
        $this->assertSame(16384, $sent[0]['options']['num_ctx']);
        $this->assertFalse($sent[0]['think']);
        $this->assertSame('30m', $sent[0]['keep_alive']);
        $this->assertTrue($client->hasModel(['civ13-help-qwen3-8b:latest']), 'Ollama lists it with its :latest tag');
    }

    public function testAMissingDefaultModelSaysWhereItLives(): void
    {
        $logger = new \Psr\Log\NullLogger();
        $missing = new OllamaClient('http://localhost:11434', Services::DEFAULT_MODEL, static fn() => resolve(json_encode(['models' => [['name' => 'gemma3:27b']]])));
        $other = new OllamaClient('http://localhost:11434', 'llama3.1:8b', static fn() => resolve(json_encode(['models' => [['name' => 'gemma3:27b']]])));

        $this->assertStringContainsString('the Ollama on the X16', (string) self::settle(Services::checkOllama($missing, $logger)));
        $this->assertStringContainsString('ollama pull <model>', (string) self::settle(Services::checkOllama($other, $logger)));
    }

    public function testAThinkingModelThatOnlyReasonedIsExplained(): void
    {
        $client = self::client(static fn() => resolve(json_encode(['message' => ['role' => 'assistant', 'content' => '', 'thinking' => 'Let me think about the newsletter…']])));

        $this->expectExceptionMessage('set OLLAMA_THINK=0');
        self::settle($client->chat([['role' => 'user', 'content' => 'hi']], null));
    }
}
