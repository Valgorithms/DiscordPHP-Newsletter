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

use Newsletter\Http\Dns;

final class DnsTest extends TestCase
{
    protected function tearDown(): void
    {
        putenv('DNS_NAMESERVER');
        Dns::reset();
    }

    public function testReadsPowerShellNameserversIpv4First(): void
    {
        $output = "fe80::1%12\r\n192.168.1.1\r\nfec0:0:0:ffff::1\r\n\r\n2001:4860:4860::8888\r\n192.168.1.1\r\nnot an address\r\n8.8.4.4\r\n";

        $this->assertSame(['192.168.1.1', '8.8.4.4', 'fe80::1', '2001:4860:4860::8888'], Dns::parse($output));
        $this->assertSame([], Dns::parse(''));
    }

    public function testAConfiguredNameserverIsUsedWithoutALookup(): void
    {
        Dns::reset();
        putenv('DNS_NAMESERVER= 1.1.1.1 ');

        $this->assertSame('1.1.1.1', Dns::nameserver());
        $this->assertSame(['dnsConfig' => '1.1.1.1', 'socket_options' => ['dns' => '1.1.1.1']], Dns::discordOptions());
    }

    public function testTheNameserverIsLookedUpOnce(): void
    {
        Dns::reset('10.0.0.1');
        putenv('DNS_NAMESERVER=1.1.1.1'); // read only by a lookup, which has already happened

        $this->assertSame('10.0.0.1', Dns::nameserver());
        $this->assertInstanceOf(\React\Socket\ConnectorInterface::class, Dns::connector());
    }
}
