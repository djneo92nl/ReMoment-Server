<?php

namespace Tests\Unit\Upnp;

use App\Integrations\Upnp\Server\SsdpPackets;
use PHPUnit\Framework\TestCase;

class SsdpPacketsTest extends TestCase
{
    private const UDN = 'uuid:11111111-2222-3333-4444-555555555555';

    public function test_a_search_for_everything_gets_every_target(): void
    {
        $targets = SsdpPackets::matching(self::UDN, 'ssdp:all');

        $this->assertSame(['upnp:rootdevice', self::UDN, 'urn:schemas-upnp-org:device:MediaServer:1',
            'urn:schemas-upnp-org:service:ContentDirectory:1', 'urn:schemas-upnp-org:service:ConnectionManager:1'], array_column($targets, 0));
    }

    public function test_a_specific_search_gets_only_its_target(): void
    {
        $this->assertSame([['urn:schemas-upnp-org:device:MediaServer:1', self::UDN.'::urn:schemas-upnp-org:device:MediaServer:1']],
            SsdpPackets::matching(self::UDN, 'urn:schemas-upnp-org:device:MediaServer:1'));
        $this->assertSame([], SsdpPackets::matching(self::UDN, 'urn:schemas-upnp-org:device:MediaRenderer:1'));
    }

    public function test_it_reads_an_m_search_and_clamps_mx(): void
    {
        $raw = "M-SEARCH * HTTP/1.1\r\nHOST: 239.255.255.250:1900\r\nMAN: \"ssdp:discover\"\r\nMX: 99\r\nST: ssdp:all\r\n\r\n";

        $this->assertSame(['st' => 'ssdp:all', 'mx' => 5], SsdpPackets::parseSearch($raw));
        $this->assertSame(1, SsdpPackets::parseSearch(str_replace('MX: 99', 'MX: 0', $raw))['mx']);
    }

    public function test_it_ignores_what_is_not_an_m_search(): void
    {
        $this->assertNull(SsdpPackets::parseSearch("NOTIFY * HTTP/1.1\r\nNT: upnp:rootdevice\r\n\r\n"));
        $this->assertNull(SsdpPackets::parseSearch("M-SEARCH * HTTP/1.1\r\nMAN: \"other\"\r\nST: ssdp:all\r\n\r\n"));
        $this->assertNull(SsdpPackets::parseSearch("M-SEARCH * HTTP/1.1\r\nMAN: \"ssdp:discover\"\r\n\r\n"));
        $this->assertNull(SsdpPackets::parseSearch('garbage'));
    }

    public function test_the_response_and_the_notifications_carry_what_a_client_needs(): void
    {
        $response = SsdpPackets::searchResponse('upnp:rootdevice', self::UDN.'::upnp:rootdevice', 'http://192.168.1.5:8080/upnp/description.xml');
        $this->assertStringStartsWith("HTTP/1.1 200 OK\r\n", $response);
        $this->assertStringContainsString("LOCATION: http://192.168.1.5:8080/upnp/description.xml\r\n", $response);
        $this->assertStringContainsString("ST: upnp:rootdevice\r\n", $response);
        $this->assertStringContainsString('USN: '.self::UDN."::upnp:rootdevice\r\n", $response);
        $this->assertStringEndsWith("\r\n\r\n", $response);

        $alive = SsdpPackets::notify('upnp:rootdevice', self::UDN.'::upnp:rootdevice', 'http://x/d.xml', true);
        $this->assertStringContainsString("NTS: ssdp:alive\r\n", $alive);
        $this->assertStringContainsString("LOCATION: http://x/d.xml\r\n", $alive);

        $bye = SsdpPackets::notify('upnp:rootdevice', self::UDN.'::upnp:rootdevice', 'http://x/d.xml', false);
        $this->assertStringContainsString("NTS: ssdp:byebye\r\n", $bye);
        $this->assertStringNotContainsString('LOCATION', $bye);
    }
}
