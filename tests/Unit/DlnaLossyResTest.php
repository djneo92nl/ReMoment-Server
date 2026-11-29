<?php

namespace Tests\Unit;

use App\Domain\DlnaServer\DidlWriter;
use PHPUnit\Framework\TestCase;

class DlnaLossyResTest extends TestCase
{
    private function item(?string $lossy): array
    {
        return ['id' => 'tr:1', 'parent' => 'al:1', 'kind' => 'item', 'title' => 'T', 'class' => 'object.item.audioItem.musicTrack',
            'url' => 'http://x/stream/1.flac', 'lossy_url' => $lossy, 'mime' => 'audio/flac', 'duration' => 60];
    }

    public function test_a_second_res_is_added_only_for_clients_without_flac(): void
    {
        $item = $this->item('http://x/stream/1.mp3?profile=mp3-mid');

        $this->assertSame(1, substr_count(DidlWriter::write([$item]), '<res '));
        $both = DidlWriter::write([$item], true);
        $this->assertSame(2, substr_count($both, '<res '));
        $this->assertStringContainsString('audio/mpeg', $both);
        $this->assertStringContainsString('profile=mp3-mid', $both);
    }

    public function test_no_second_res_without_a_proxy_url(): void
    {
        $this->assertSame(1, substr_count(DidlWriter::write([$this->item(null)], true), '<res '));
    }
}
