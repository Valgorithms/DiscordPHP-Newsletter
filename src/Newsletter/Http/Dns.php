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

namespace Newsletter\Http;

use React\Dns\Config\Config;
use React\EventLoop\LoopInterface;
use React\Socket\Connector;
use React\Socket\ConnectorInterface;

/**
 * The nameserver every connection uses, looked up once per process.
 *
 * A react/socket {@see Connector} built without a `dns` option reads the system
 * nameservers itself, and on Windows react/dns does that with `wmic`, which
 * recent Windows releases no longer ship: each connector then prints "'wmic' is
 * not recognized" and a `preg_match_all()` deprecation. The bot builds several
 * (the Discord gateway and REST clients, Ollama, GitHub, Steam, the publishers),
 * so this looks the nameserver up once, through PowerShell on Windows, and
 * hands it to all of them: {@see connector()} for the newsletter's own clients,
 * {@see discordOptions()} for the Discord client.
 *
 * DNS_NAMESERVER, when set, is used as is and nothing is looked up.
 *
 * @link https://github.com/reactphp/dns/issues/228
 * @link https://github.com/discord-php/DiscordPHP/pull/1568 (the same fix in DiscordPHP)
 *
 * @since 1.0.0
 */
final class Dns
{
    /** Used when the system reports no nameserver at all. */
    public const FALLBACK = '8.8.8.8';

    private static ?string $nameserver = null;

    /** The nameserver to use, looked up on first use. */
    public static function nameserver(): string
    {
        return self::$nameserver ??= self::lookup();
    }

    /** A connector that resolves through {@see nameserver()} instead of reading the system config again. */
    public static function connector(?LoopInterface $loop = null): ConnectorInterface
    {
        return new Connector(['dns' => self::nameserver()], $loop);
    }

    /**
     * The options that make the Discord client use {@see nameserver()} too, for
     * its own DNS config and for its gateway and REST connectors.
     *
     * @return array{dnsConfig: string, socket_options: array{dns: string}}
     */
    public static function discordOptions(): array
    {
        return ['dnsConfig' => self::nameserver(), 'socket_options' => ['dns' => self::nameserver()]];
    }

    /**
     * Valid, unique nameserver addresses from line-separated output, IPv4 ones
     * first. Windows' site-local placeholders for unconfigured adapters
     * (`fec0:…`) are skipped, and an IPv6 zone index (`%12`) is dropped.
     *
     * @return list<string>
     */
    public static function parse(string $output): array
    {
        $ipv4 = $ipv6 = [];
        foreach (preg_split('/\R/', $output) ?: [] as $line) {
            $ip = trim($line);
            if (str_contains($ip, ':') && ($pos = strpos($ip, '%')) !== false) {
                $ip = substr($ip, 0, $pos);
            }
            if ($ip === '' || @inet_pton($ip) === false) {
                continue;
            }
            if (! str_contains($ip, ':')) {
                $ipv4[$ip] = $ip;
            } elseif (stripos($ip, 'fec0:') !== 0) {
                $ipv6[$ip] = $ip;
            }
        }

        return array_values($ipv4 + $ipv6);
    }

    /** Forgets the looked-up nameserver (for tests). */
    public static function reset(?string $nameserver = null): void
    {
        self::$nameserver = $nameserver;
    }

    private static function lookup(): string
    {
        $configured = getenv('DNS_NAMESERVER');
        if (is_string($configured) && trim($configured) !== '') {
            return trim($configured);
        }

        if (DIRECTORY_SEPARATOR !== '\\') {
            return Config::loadSystemConfigBlocking()->nameservers[0] ?? self::FALLBACK;
        }

        $nameservers = [];
        if (function_exists('shell_exec')) {
            $output = @shell_exec('powershell -NoProfile -NonInteractive -Command "Get-DnsClientServerAddress | Select-Object -ExpandProperty ServerAddresses" 2>NUL');
            $nameservers = is_string($output) ? self::parse($output) : [];
        }

        return $nameservers[0] ?? self::FALLBACK;
    }
}
