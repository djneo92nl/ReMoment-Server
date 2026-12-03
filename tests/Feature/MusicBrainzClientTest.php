<?php

namespace Tests\Feature;

use App\Services\MusicBrainz\MusicBrainzClient;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\TestCase;

class MusicBrainzClientTest extends TestCase
{
    public function test_requests_of_separate_clients_share_one_slot_a_second(): void
    {
        $slept = 0;
        Sleep::fake();
        Sleep::whenFakingSleep(function ($duration) use (&$slept) {
            $slept += (int) $duration->totalMilliseconds;
        });
        Http::fake(['musicbrainz.org/*' => Http::response(['artists' => []])]);

        (new MusicBrainzClient)->get('artist', ['query' => 'a']);
        (new MusicBrainzClient)->get('artist', ['query' => 'b']);

        Http::assertSentCount(2);
        // The second client waited for the slot the first one took (the fake sleep does not move the clock).
        $this->assertGreaterThan(MusicBrainzClient::SPACING_MS - 200, $slept);
    }

    public function test_a_busy_answer_is_retried_before_it_throws(): void
    {
        Sleep::fake();
        Http::fakeSequence('musicbrainz.org/*')
            ->push('', 503)
            ->push(['artists' => [['id' => 'a1', 'name' => 'X', 'score' => 100]]]);

        $this->assertSame('a1', (new MusicBrainzClient)->searchArtists('X')[0]['id']);
        Http::assertSentCount(2);
    }

    public function test_a_busy_answer_that_stays_throws_after_two_retries(): void
    {
        Sleep::fake();
        Http::fake(['musicbrainz.org/*' => Http::response('', 503)]);

        try {
            (new MusicBrainzClient)->get('artist', ['query' => 'x']);
            $this->fail('Expected the 503 to throw.');
        } catch (RequestException $e) {
            $this->assertStringContainsString('MusicBrainz is busy', MusicBrainzClient::failureMessage($e));
        }
        Http::assertSentCount(3);
    }

    public function test_a_slot_held_elsewhere_is_waited_for(): void
    {
        Sleep::fake();
        Http::fake(['musicbrainz.org/*' => Http::response(['artists' => []])]);
        Cache::put('musicbrainz:next-slot', (int) (microtime(true) * 1000) + 800, 60);

        (new MusicBrainzClient)->get('artist', ['query' => 'a']);

        Sleep::assertSlept(fn ($duration) => $duration->totalMilliseconds > 500);
    }
}
