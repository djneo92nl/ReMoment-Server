<?php

namespace Tests\Feature;

use App\Domain\Clients\ClientUpdates;
use App\Domain\Clients\EspImage;
use App\Mcp\Servers\ReMomentServer;
use App\Mcp\Tools\Clients;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Support\SignsInAsAdmin;
use Tests\TestCase;

/** Updates for client apps and firmware: publish with the admin token, manifest and file open (docs/api/client-updates.md). */
class ClientUpdatesTest extends TestCase
{
    use RefreshDatabase, SignsInAsAdmin;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    private function apk(string $filler = 'x'): string
    {
        $path = tempnam(sys_get_temp_dir(), 'apk');
        $zip = new \ZipArchive;
        $zip->open($path, \ZipArchive::OVERWRITE);
        $zip->addFromString('AndroidManifest.xml', $filler);
        $zip->close();
        $content = file_get_contents($path);
        unlink($path);

        return $content;
    }

    /** An app image as esptool writes it, without real segments. */
    private function firmware(string $chip = 'esp32s3', int $appMagic = 0xABCD5432): string
    {
        $body = "\xE9".str_repeat("\0", 11).pack('v', EspImage::CHIPS[$chip]).str_repeat("\0", 9)."\x01".str_repeat("\0", 8).pack('V', $appMagic).str_repeat('code', 100);

        return $body.hash('sha256', $body, true);
    }

    private function publish(string $type, string $content, int $code, array $fields = []): TestResponse
    {
        return $this->post("/api/admin/client-updates/{$type}", $fields + [
            'file' => UploadedFile::fake()->createWithContent('app.bin', $content),
            'version_code' => $code,
            'version_name' => "0.1.{$code}",
        ], $this->adminHeaders() + ['Accept' => 'application/json']);
    }

    public function test_a_published_apk_is_offered_and_downloaded_without_a_login(): void
    {
        $this->getJson('/api/client-updates/moment/update.json')->assertStatus(404)->assertJsonPath('error', 'not_found');

        $apk = $this->apk();
        $this->publish('moment', $apk, 12, ['notes' => 'Faster covers'])->assertCreated()->assertJsonPath('data.version_code', 12);

        $this->getJson('/api/client-updates/moment/update.json')->assertOk()->assertExactJson([
            'versionCode' => 12, 'versionName' => '0.1.12', 'notes' => 'Faster covers', 'file' => 'moment-12.apk', 'apk' => 'moment-12.apk',
            'size' => strlen($apk), 'sha256' => hash('sha256', $apk), 'md5' => md5($apk),
        ]);

        $download = $this->get('/api/client-updates/moment/moment-12.apk')->assertOk()
            ->assertHeader('Content-Type', 'application/vnd.android.package-archive')
            ->assertHeader('Content-Length', (string) strlen($apk));
        $this->assertSame($apk, $download->streamedContent());
    }

    public function test_esp32_firmware_is_served_the_way_http_update_reads_it(): void
    {
        $bin = $this->firmware();
        $this->publish('touch-7b', $bin, 3)->assertCreated();

        $this->getJson('/api/client-updates/touch-7b/update.json')->assertOk()->assertJsonPath('file', 'touch-7b-3.bin')->assertJsonMissingPath('apk');
        $this->get('/api/client-updates/touch-7b/touch-7b-3.bin')->assertOk()
            ->assertHeader('Content-Type', 'application/octet-stream')
            ->assertHeader('Content-Length', (string) strlen($bin))
            ->assertHeader('x-MD5', md5($bin));
        // Another board with the same chip is offered nothing.
        $this->getJson('/api/client-updates/touch-es3c28p/update.json')->assertStatus(404);
    }

    public function test_firmware_that_would_not_boot_is_refused(): void
    {
        $good = $this->firmware();
        $cases = [
            'not an ESP32' => $this->apk(),
            'built for esp32,' => $this->firmware('esp32'),
            'not an app image' => $this->firmware('esp32s3', 0),
            'damaged or incomplete' => substr($good, 0, -5),
        ];

        foreach ($cases as $message => $content) {
            $this->assertStringContainsString($message, $this->publish('touch-7b', $content, 3)->assertStatus(422)->json('errors.file.0'));
        }
        $this->publish('touch-7b', str_repeat('x', 6400 * 1024 + 1), 3)->assertStatus(422)->assertJsonValidationErrors('file');
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_bad_uploads_are_refused_and_leave_nothing_behind(): void
    {
        $this->publish('moment', 'not a zip', 12)->assertStatus(422)->assertJsonValidationErrors('file');
        $this->publish('moment', $this->firmware(), 12)->assertStatus(422)->assertJsonValidationErrors('file');
        foreach ([0, -1, ClientUpdates::MAX_VERSION_CODE + 1] as $code) {
            $this->publish('moment', $this->apk(), $code)->assertStatus(422)->assertJsonValidationErrors('version_code');
        }
        $this->publish('moment', $this->apk(), 12, ['version_name' => ''])->assertStatus(422)->assertJsonValidationErrors('version_name');
        $this->publish('toaster', $this->apk(), 12)->assertStatus(404);

        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_a_version_must_be_newer_than_the_published_one(): void
    {
        $this->publish('moment', $this->apk('first'), 12)->assertCreated();

        foreach ([12, 11] as $code) {
            $this->publish('moment', $this->apk('second'), $code)->assertStatus(409)->assertJsonPath('error', 'version_not_newer');
        }
        $this->assertSame($this->apk('first'), $this->get('/api/client-updates/moment/moment-12.apk')->streamedContent());
    }

    public function test_a_file_without_its_release_facts_is_neither_offered_nor_served(): void
    {
        $this->publish('moment', $this->apk(), 12)->assertCreated();
        // What an upload that stopped halfway leaves.
        Storage::disk('local')->put('client-updates/moment/moment-13.apk', 'half');
        Storage::disk('local')->put('client-updates/moment/.abc.part', 'half');

        $this->getJson('/api/client-updates/moment/update.json')->assertJsonPath('versionCode', 12);
        foreach (['moment-13.apk', '.abc.part', '12.json', '..%2Fmoment%2Fmoment-12.apk'] as $file) {
            $this->get("/api/client-updates/moment/{$file}")->assertStatus(404);
        }
        $this->publish('moment', $this->apk('whole'), 13)->assertCreated();
        $this->assertSame($this->apk('whole'), $this->get('/api/client-updates/moment/moment-13.apk')->streamedContent());
    }

    public function test_three_releases_are_kept_and_a_withdrawn_one_gives_way_to_the_one_before(): void
    {
        foreach ([1, 2, 3, 10] as $code) {
            $this->publish('moment', $this->apk(), $code)->assertCreated();
        }
        $releases = $this->getJson('/api/admin/client-updates', $this->adminHeaders())->assertOk()->assertJsonPath('data.0.type', 'moment')->json('data.0.releases');
        $this->assertSame([10, 3, 2], array_column($releases, 'version_code'));
        $this->get('/api/client-updates/moment/moment-1.apk')->assertStatus(404);

        $this->deleteJson('/api/admin/client-updates/moment/10', [], $this->adminHeaders())->assertOk();
        $this->getJson('/api/client-updates/moment/update.json')->assertJsonPath('versionCode', 3);
        $this->deleteJson('/api/admin/client-updates/moment/10', [], $this->adminHeaders())->assertStatus(404);
    }

    public function test_publishing_needs_the_admin_token(): void
    {
        $this->assertNeedsAdminToken([
            ['GET', '/api/admin/client-updates'], ['POST', '/api/admin/client-updates/moment'], ['DELETE', '/api/admin/client-updates/moment/1'],
        ]);
    }

    public function test_the_mcp_tool_lists_and_withdraws(): void
    {
        $this->publish('moment', $this->apk(), 12)->assertCreated();
        request()->headers->set('Authorization', $this->adminHeaders()['Authorization']);

        ReMomentServer::tool(Clients::class, ['action' => 'updates'])->assertOk()->assertSee('moment-12.apk');
        ReMomentServer::tool(Clients::class, ['action' => 'withdraw_update'])->assertHasErrors();
        ReMomentServer::tool(Clients::class, ['action' => 'withdraw_update', 'client_type' => 'moment', 'version_code' => 12])->assertHasErrors(['confirmation_required']);
        ReMomentServer::tool(Clients::class, ['action' => 'withdraw_update', 'client_type' => 'moment', 'version_code' => 12, 'confirm' => true])->assertOk();
        $this->assertNull(ClientUpdates::latest('moment'));
    }

    public function test_every_type_is_complete(): void
    {
        foreach (ClientUpdates::types() as $type) {
            $row = ClientUpdates::type($type);
            $this->assertMatchesRegularExpression('/^[a-z0-9-]+$/', $type);
            $this->assertLessThanOrEqual(300 * 1024, $row['max_kb']);
            $this->assertTrue($row['format'] !== 'esp32' || isset(EspImage::CHIPS[$row['chip']]), $type);
        }
    }
}
