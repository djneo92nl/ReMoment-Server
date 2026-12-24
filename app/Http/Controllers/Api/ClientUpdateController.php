<?php

namespace App\Http\Controllers\Api;

use App\Domain\Clients\ClientUpdates;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Updates for client apps and firmware (docs/api/client-updates.md): the manifest and the file are open like the rest
 * of the client API, publishing and withdrawing need the admin token.
 */
class ClientUpdateController extends Controller
{
    /** The newest release, in the shape the clients' updaters read; `file` is relative to this address. */
    public function manifest(string $type): JsonResponse
    {
        $release = ClientUpdates::known($type) ? ClientUpdates::latest($type) : null;
        if ($release === null) {
            return $this->notFound('There is no update for this client.');
        }

        return response()->json([
            'versionCode' => $release['version_code'],
            'versionName' => $release['version_name'],
            'notes' => $release['notes'],
            'file' => $release['file'],
            'size' => $release['size'],
            'sha256' => $release['sha256'],
            'md5' => $release['md5'],
        ] + (ClientUpdates::type($type)['format'] === 'apk' ? ['apk' => $release['file']] : []))
            ->header('Cache-Control', 'no-cache');
    }

    public function download(string $type, string $file): BinaryFileResponse|JsonResponse
    {
        $release = ClientUpdates::known($type) ? ClientUpdates::release($type, $file) : null;
        if ($release === null) {
            return $this->notFound('There is no such update file.');
        }

        // x-MD5: Arduino's HTTPUpdate compares it with what it wrote to the flash.
        return response()->download(ClientUpdates::path($type, $release), $file, [
            'Content-Type' => ClientUpdates::type($type)['mime'],
            'x-MD5' => $release['md5'],
        ]);
    }

    public function index(): JsonResponse
    {
        return response()->json(['data' => array_map(fn (string $type) => [
            'type' => $type,
            'label' => ClientUpdates::type($type)['label'],
            'format' => ClientUpdates::type($type)['format'],
            'releases' => ClientUpdates::releases($type),
        ], ClientUpdates::types())]);
    }

    public function store(Request $request, string $type): JsonResponse
    {
        if (!ClientUpdates::known($type)) {
            return $this->notFound('Unknown client type.');
        }

        $rules = ClientUpdates::type($type);
        $data = $request->validate([
            'file' => ['required', 'file', 'max:'.$rules['max_kb']],
            'version_code' => ['required', 'integer', 'min:1', 'max:'.ClientUpdates::MAX_VERSION_CODE],
            'version_name' => ['required', 'string', 'max:50'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        if ($problem = ClientUpdates::problem($type, $request->file('file')->getRealPath())) {
            throw ValidationException::withMessages(['file' => [$problem]]);
        }

        try {
            $release = ClientUpdates::publish($type, $request->file('file'), (int) $data['version_code'], $data['version_name'], (string) ($data['notes'] ?? ''));
        } catch (\DomainException $e) {
            return response()->json(['error' => 'version_not_newer', 'message' => $e->getMessage()], 409);
        }

        return response()->json(['data' => $release], 201);
    }

    public function destroy(string $type, int $versionCode): JsonResponse
    {
        return ClientUpdates::known($type) && ClientUpdates::withdraw($type, $versionCode)
            ? response()->json(['status' => 'ok'])
            : $this->notFound('There is no such release.');
    }

    private function notFound(string $message): JsonResponse
    {
        return response()->json(['error' => 'not_found', 'message' => $message], 404);
    }
}
