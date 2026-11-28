<?php

namespace Tests\Unit\Import;

use App\Domain\Import\DlnaResourcePicker;
use PHPUnit\Framework\TestCase;

class DlnaResourcePickerTest extends TestCase
{
    public function test_it_drops_the_servers_own_transcode(): void
    {
        $picked = DlnaResourcePicker::pick([
            ['url' => 'http://nas/t.mp3', 'mime' => 'audio/mpeg', 'size' => 9_000_000, 'transcoded' => true],
            ['url' => 'http://nas/o.flac', 'mime' => 'audio/flac', 'size' => 30_000_000, 'transcoded' => false],
        ]);

        $this->assertSame('http://nas/o.flac', $picked['resource']['url']);
        $this->assertFalse($picked['transcode_only']);
    }

    public function test_the_largest_original_wins_then_bitrate_then_lossless(): void
    {
        $this->assertSame('http://nas/big', DlnaResourcePicker::pick([
            ['url' => 'http://nas/small', 'size' => 1000],
            ['url' => 'http://nas/big', 'size' => 5000],
        ])['resource']['url']);

        $this->assertSame('http://nas/fast', DlnaResourcePicker::pick([
            ['url' => 'http://nas/slow', 'size' => 5000, 'bitrate' => 100],
            ['url' => 'http://nas/fast', 'size' => 5000, 'bitrate' => 200],
        ])['resource']['url']);

        $this->assertSame('http://nas/flac', DlnaResourcePicker::pick([
            ['url' => 'http://nas/mp3', 'mime' => 'audio/mpeg'],
            ['url' => 'http://nas/flac', 'mime' => 'audio/flac'],
        ])['resource']['url']);
    }

    public function test_transcode_only_is_reported_and_an_empty_item_gives_null(): void
    {
        $picked = DlnaResourcePicker::pick([['url' => 'http://nas/t.mp3', 'transcoded' => true]]);

        $this->assertTrue($picked['transcode_only']);
        $this->assertNull(DlnaResourcePicker::pick([]));
        $this->assertNull(DlnaResourcePicker::pick([['url' => '']]));
    }

    public function test_the_filename_is_safe_and_has_the_right_extension(): void
    {
        $name = DlnaResourcePicker::filename(
            ['artist' => 'AC/DC', 'title' => 'Back: In Black?', 'track_number' => 6],
            ['url' => 'http://nas/MediaItems/12', 'mime' => 'audio/flac'],
        );
        $this->assertSame('AC_DC - 06 Back_ In Black_.flac', $name);

        $this->assertSame('track.mp3', DlnaResourcePicker::filename([], ['url' => 'http://nas/a/b/x.MP3?foo=1']));
        $this->assertSame('track.bin', DlnaResourcePicker::filename([], ['url' => 'http://nas/stream/12']));
    }
}
