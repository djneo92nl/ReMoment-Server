<?php

namespace Tests\Feature;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Tests\TestCase;

/** Caddy sends the local files where the Caddyfile says it can (docs/architecture/frankenphp.md). */
class ServeFilesThroughCaddyTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        parent::setUp();

        $this->path = tempnam(sys_get_temp_dir(), 'remoment-test-');
        file_put_contents($this->path, 'the file');
        Route::get('/_test/file', fn () => response()->file($this->path, ['Content-Type' => 'audio/flac']));
    }

    protected function tearDown(): void
    {
        @unlink($this->path);
        // Static in Symfony, and nothing switches it off again.
        (new \ReflectionProperty(BinaryFileResponse::class, 'trustXSendfileTypeHeader'))->setValue(null, false);

        parent::tearDown();
    }

    public function test_a_local_file_is_handed_to_caddy_when_the_caddyfile_offers_it(): void
    {
        $response = $this->withServerVariables(['REMOMENT_SENDFILE' => '1'])->get('/_test/file')->assertOk();

        $this->assertSame(realpath($this->path), rawurldecode($response->headers->get('X-Accel-Redirect')));
        $this->assertSame('audio/flac', $response->headers->get('Content-Type'));
        $this->assertSame('', $response->streamedContent());
    }

    public function test_php_sends_the_file_itself_without_caddy_and_ignores_a_clients_sendfile_headers(): void
    {
        BinaryFileResponse::trustXSendfileTypeHeader();

        $response = $this->get('/_test/file', ['X-Sendfile-Type' => 'X-Sendfile', 'X-Accel-Mapping' => '/=/'])->assertOk();

        $this->assertFalse($response->headers->has('X-Sendfile'));
        $this->assertFalse($response->headers->has('X-Accel-Redirect'));
        $this->assertSame('the file', $response->streamedContent());
    }

    public function test_a_file_deleted_after_sending_is_not_handed_to_caddy(): void
    {
        $request = Request::create('/', server: ['HTTP_X_SENDFILE_TYPE' => 'X-Accel-Redirect', 'HTTP_X_ACCEL_MAPPING' => '/=/']);
        BinaryFileResponse::trustXSendfileTypeHeader();

        $response = app(\App\Http\Controllers\DiagnosticsController::class)->download($request)->prepare($request);

        $this->assertFalse($response->headers->has('X-Accel-Redirect'));
        @unlink($response->getFile()->getPathname());
    }
}
