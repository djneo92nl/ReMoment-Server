<?php

namespace App\Domain\Import;

use App\Models\File;
use App\Models\FileAnalysis;
use App\Models\FileEmbedding;
use App\Models\Media\Metadata;
use App\Models\Media\Track;
use App\Models\TrackFile;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * The source side of "import from another ReMoment server" (docs/architecture/import-and-dlna-server.md, part B): one
 * re-appliable, versioned record per local track, with what this server already computed (analysis results, embedding,
 * enrichment metadata), and a manifest that says which model versions produced it. The importer applies the derived data
 * only when the downloaded file's sha256 equals `file.sha256`.
 *
 * Own files only: a track without a present original file is not in the export; Spotify ids and DLNA urls never are.
 */
final class LibraryExport
{
    /** Bumped when a record changes shape; an importer refuses a format it does not know. */
    public const FORMAT = 1;

    /** Metadata sources that are not knowledge about the music: where a file or stream lives. */
    private const LOCATION_KEYS = ['dlna_url', 'external_id'];

    /** @return array<string, mixed> */
    public static function manifest(): array
    {
        return [
            'format' => self::FORMAT,
            'server_id' => ServerIdentity::id(),
            'counts' => ['tracks' => self::tracks()->count()],
            'models' => [
                'embedding' => FileEmbedding::query()->select('model', 'dimensions')->distinct()->get()->map(fn ($e) => ['model' => $e->model, 'dimensions' => (int) $e->dimensions])->all(),
                // What an importer compares with its own stage versions before it applies a stage.
                'analysis_stages' => FileAnalysis::query()->whereNotNull('stages')->limit(200)->pluck('stages')
                    ->reduce(function (array $carry, $stages) {
                        foreach ((array) $stages as $stage => $info) {
                            $version = is_array($info) ? ($info['version'] ?? null) : null;
                            if ($version !== null) {
                                $carry[$stage][$version] = true;
                            }
                        }

                        return $carry;
                    }, []),
            ],
        ];
    }

    /** Local tracks: a present original file of our own. */
    public static function tracks(): Builder
    {
        return Track::query()->whereExists(fn ($q) => $q->selectRaw('1')->from('track_files')->join('files', 'files.id', '=', 'track_files.file_id')
            ->whereColumn('track_files.track_id', 'tracks.id')->where('track_files.role', TrackFile::ORIGINAL)->where('files.status', File::PRESENT));
    }

    /**
     * A page of records after $cursor (a track id; 0 for the start), in id order.
     *
     * @return array{data: list<array<string, mixed>>, next_cursor: int|null}
     */
    public static function page(int $cursor, int $limit, bool $embeddings = true): array
    {
        $limit = max(1, min(500, $limit));
        $tracks = self::tracks()->where('tracks.id', '>', $cursor)->orderBy('tracks.id')->limit($limit)->get();
        $tracks->load(['album.artist', 'artist']);

        return [
            'data' => $tracks->map(fn (Track $t) => self::record($t, $embeddings))->all(),
            'next_cursor' => $tracks->count() === $limit ? (int) $tracks->last()->id : null,
        ];
    }

    /** @return array<string, mixed>|null null when the track has no present original file */
    public static function record(Track $track, bool $embeddings = true): ?array
    {
        $links = $track->trackFiles()->with('file')->get()->filter(fn (TrackFile $l) => $l->role === TrackFile::ORIGINAL && $l->file?->status === File::PRESENT);
        $file = ($links->first(fn (TrackFile $l) => $l->is_primary) ?? $links->first())?->file;
        if ($file === null) {
            return null;
        }

        $analysis = FileAnalysis::where('file_id', $file->id)->first();
        $embedding = $embeddings ? FileEmbedding::where('file_id', $file->id)->first() : null;
        $album = $track->album;

        return [
            'format' => self::FORMAT,
            'id' => $track->id,
            'identity' => [
                'title' => $track->name, 'artist' => $track->artist?->name, 'album_artist' => $album?->artist?->name, 'album' => $album?->name,
                'track_number' => $track->metaInt('track_number'), 'disc_number' => $track->metaInt('disc_number'),
                'year' => $album?->released_at?->format('Y'), 'released_at' => $album?->released_at?->format('Y-m-d'), 'duration' => $file->duration ?? $track->duration,
                'mbid' => $track->metaValue('mbid'), 'isrc' => $track->metaValue('isrc'),
                'acoustid_id' => $analysis?->acoustid_id, 'acoustid_recording_mbid' => $analysis?->acoustid_recording_mbid,
            ],
            'file' => [
                'sha256' => $file->hash, 'size' => $file->size, 'extension' => $file->extension, 'mime' => $file->mime_type, 'codec' => $file->codec,
                'bitrate' => $file->bitrate, 'sample_rate' => $file->sample_rate, 'bit_depth' => $file->bit_depth, 'channels' => $file->channels,
                // Relative: the importer joins it to the address it already uses for this server.
                'stream' => '/stream/'.$track->id.($file->extension ? '.'.$file->extension : ''),
            ],
            'metadata' => self::metadata($track),
            'album_metadata' => $album ? self::metadata($album) : [],
            'artist_metadata' => $track->artist ? self::metadata($track->artist) : [],
            'analysis' => $analysis ? self::analysis($analysis) : null,
            'embedding' => $embedding ? ['model' => $embedding->model, 'dimensions' => (int) $embedding->dimensions, 'content_hash' => $embedding->content_hash, 'vector' => base64_encode((string) $embedding->vector)] : null,
        ];
    }

    /** Knowledge rows (genres, tags, lyrics, bios, similar ...) without where a file or stream lives. @return list<array{key: string, value: ?string, type: ?string, source: ?string}> */
    private static function metadata(Model $model): array
    {
        return Metadata::where('metadatable_type', $model->getMorphClass())->where('metadatable_id', $model->getKey())
            ->whereNull('parent_id')->whereNotIn('key', self::LOCATION_KEYS)->get()
            ->reject(fn (Metadata $m) => in_array($m->source, ['files'], true) || str_starts_with((string) $m->source, 'dlna') || str_starts_with((string) $m->source, 'spotify'))
            ->map(fn (Metadata $m) => ['key' => $m->key, 'value' => $m->value, 'type' => $m->type, 'source' => $m->source])->values()->all();
    }

    /** The result columns of an analysis plus the stage versions that produced them. @return array<string, mixed> */
    private static function analysis(FileAnalysis $analysis): array
    {
        $out = ['stages' => $analysis->stages, 'content_hash' => $analysis->content_hash, 'analyzed_at' => $analysis->analyzed_at?->toIso8601String()];
        foreach (FileAnalysis::RESULTS as $column) {
            $out[$column] = $analysis->{$column};
        }

        return $out;
    }
}
