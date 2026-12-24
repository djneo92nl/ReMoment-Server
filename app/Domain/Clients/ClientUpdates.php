<?php

namespace App\Domain\Clients;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Updates for client apps and firmware (docs/api/client-updates.md): the server stores and serves files built and
 * signed elsewhere. Types are the rows of config/client_updates.php.
 *
 * A release is two files in `client-updates/{type}/` on the local disk: `{type}-{version_code}.{ext}` and
 * `{version_code}.json` with its facts. The JSON is renamed into place last and removed first, and nothing without a
 * JSON is ever listed or served, so a client never sees a release whose file is not complete.
 *
 * @phpstan-type Release array{version_code: int, version_name: string, notes: string, file: string, size: int, sha256: string, md5: string, published_at: string}
 */
final class ClientUpdates
{
    /** Android's versionCode is a signed 32-bit integer. */
    public const MAX_VERSION_CODE = 2147483647;

    /** @return list<string> */
    public static function types(): array
    {
        return array_keys(config('client_updates.types'));
    }

    public static function known(string $type): bool
    {
        return in_array($type, self::types(), true);
    }

    /** @return array{label: string, format: string, max_kb: int, chip?: string, extension: string, mime: string} */
    public static function type(string $type): array
    {
        $row = config('client_updates.types')[$type];

        return $row + config('client_updates.formats')[$row['format']];
    }

    /** @return list<Release> newest first */
    public static function releases(string $type): array
    {
        $releases = [];
        foreach (self::disk()->files(self::directory($type)) as $path) {
            if (!preg_match('~/\d+\.json$~', $path)) {
                continue;
            }
            $release = json_decode((string) self::disk()->get($path), true);
            if (is_array($release) && self::disk()->exists(self::directory($type).'/'.$release['file'])) {
                $releases[] = $release;
            }
        }
        usort($releases, fn (array $a, array $b) => $b['version_code'] <=> $a['version_code']);

        return $releases;
    }

    /** @return Release|null */
    public static function latest(string $type): ?array
    {
        return self::releases($type)[0] ?? null;
    }

    /** @return Release|null the release a file name belongs to; nothing else in the directory is served */
    public static function release(string $type, string $file): ?array
    {
        return array_column(self::releases($type), null, 'file')[$file] ?? null;
    }

    public static function path(string $type, array $release): string
    {
        return self::disk()->path(self::directory($type).'/'.$release['file']);
    }

    /** Why the content is not a file of this type, or null when it is. Says nothing about who signed an APK: Android checks that. */
    public static function problem(string $type, string $path): ?string
    {
        $row = self::type($type);
        if ($row['format'] === 'esp32') {
            return EspImage::problem($path, $row['chip']);
        }

        $zip = new \ZipArchive;
        if ($zip->open($path, \ZipArchive::RDONLY) !== true) {
            return 'This is not a complete APK file.';
        }
        $found = $zip->locateName('AndroidManifest.xml') !== false;
        $zip->close();

        return $found ? null : 'This is not an Android app (it has no AndroidManifest.xml).';
    }

    /**
     * Publish a file as the newest release and drop the ones beyond `keep`.
     *
     * @return Release
     *
     * @throws \DomainException when the version is not newer than the published one
     */
    public static function publish(string $type, UploadedFile $upload, int $code, string $name, string $notes): array
    {
        return self::locked($type, function () use ($type, $upload, $code, $name, $notes) {
            $latest = self::latest($type);
            if ($latest !== null && $code <= $latest['version_code']) {
                throw new \DomainException("Version code {$code} is not newer than the published {$latest['version_code']} ({$latest['version_name']}).");
            }

            $directory = self::directory($type);
            $file = "{$type}-{$code}.".self::type($type)['extension'];
            $part = '.'.Str::random(16).'.part';

            try {
                if ($upload->storeAs($directory, $part, 'local') === false || self::disk()->size("{$directory}/{$part}") !== $upload->getSize()) {
                    throw new \RuntimeException('The file could not be stored (is the disk full?).');
                }

                $release = [
                    'version_code' => $code,
                    'version_name' => $name,
                    'notes' => $notes,
                    'file' => $file,
                    'size' => self::disk()->size("{$directory}/{$part}"),
                    'sha256' => hash_file('sha256', self::disk()->path("{$directory}/{$part}")),
                    'md5' => hash_file('md5', self::disk()->path("{$directory}/{$part}")),
                    'published_at' => now()->toIso8601String(),
                ];
                $json = json_encode($release, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

                if (!self::disk()->move("{$directory}/{$part}", "{$directory}/{$file}")
                    || !self::disk()->put("{$directory}/{$part}", $json)
                    || !self::disk()->move("{$directory}/{$part}", "{$directory}/{$code}.json")) {
                    throw new \RuntimeException('The release could not be stored (is the disk full?).');
                }
            } finally {
                self::disk()->delete("{$directory}/{$part}");
            }

            foreach (array_slice(self::releases($type), max(1, (int) config('client_updates.keep'))) as $old) {
                self::remove($type, $old);
            }

            return $release;
        });
    }

    /** Take a release back; the newest one left is offered again. */
    public static function withdraw(string $type, int $code): bool
    {
        return self::locked($type, function () use ($type, $code) {
            foreach (self::releases($type) as $release) {
                if ($release['version_code'] === $code) {
                    self::remove($type, $release);

                    return true;
                }
            }

            return false;
        });
    }

    /** @param Release $release */
    private static function remove(string $type, array $release): void
    {
        self::disk()->delete(self::directory($type)."/{$release['version_code']}.json");
        self::disk()->delete(self::directory($type)."/{$release['file']}");
    }

    private static function locked(string $type, \Closure $work): mixed
    {
        return Cache::lock("client_updates:{$type}", 120)->block(30, $work);
    }

    private static function directory(string $type): string
    {
        return "client-updates/{$type}";
    }

    private static function disk(): Filesystem
    {
        return Storage::disk('local');
    }
}
