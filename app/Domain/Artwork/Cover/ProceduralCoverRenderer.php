<?php

namespace App\Domain\Artwork\Cover;

/**
 * The procedural cover: no model, no network, no font (docs/architecture/playlist-covers.md, phase 2). A seeded gradient
 * in the mood's colours with a few soft shapes of the genre family's kind (horizon, rings, beams, stripes, peaks, grid, blobs),
 * drawn small with GD and scaled up, which is what makes it soft. The same parameters always give the same image. It is what
 * a playlist shows until a model result exists, or when no node is available. No title is drawn (who draws it is open).
 */
final class ProceduralCoverRenderer
{
    /** Default side of the result, in pixels (the same as the mosaic). */
    public const SIZE = 1024;

    /** Side it is drawn at before scaling up. */
    private const WORK = 256;

    /** @param  array{mood?: ?string, family?: ?string, era?: ?int, arousal?: ?float, valence?: ?float, seed?: int}  $params  @return string PNG bytes */
    public static function render(array $params, int $size = self::SIZE): string
    {
        $table = CoverScenes::table();
        $palette = array_map([self::class, 'rgb'], ($table['moods'][$params['mood'] ?? ''] ?? null)['palette'] ?? $table['neutral_palette']);
        $shape = ($table['families'][$params['family'] ?? ''] ?? [])['shape'] ?? 'blobs';
        $seed = crc32(CoverSignatureSeed::of($params));
        $rand = self::random($seed);

        $valence = (float) ($params['valence'] ?? 0.5);
        $arousal = (float) ($params['arousal'] ?? 0.5);
        $n = self::WORK;

        $image = imagecreatetruecolor($n, $n);
        imagealphablending($image, true);
        imagesavealpha($image, true);

        // Vertical gradient: brighter on top for a high valence, darker for a low one.
        [$top, $bottom] = $valence >= 0.5 ? [$palette[1], $palette[0]] : [$palette[0], $palette[2]];
        $top = self::mix($top, [255, 255, 255], 0.15 * max(0, $valence - 0.5));
        $bottom = self::mix($bottom, [0, 0, 0], 0.35 * max(0, 0.5 - $valence) + 0.2);
        for ($y = 0; $y < $n; $y++) {
            $c = self::mix($top, $bottom, $y / ($n - 1));
            imageline($image, 0, $y, $n, $y, imagecolorallocate($image, ...$c));
        }

        $count = 3 + (int) round($arousal * 4);
        match ($shape) {
            'horizon' => self::horizon($image, $palette, $rand, $n),
            'rings' => self::rings($image, $palette, $rand, $n, $count),
            'beams' => self::beams($image, $palette, $rand, $n, $count),
            'stripes' => self::stripes($image, $palette, $rand, $n, $count),
            'peaks' => self::peaks($image, $palette, $rand, $n),
            'grid' => self::grid($image, $palette, $rand, $n),
            default => self::blobs($image, $palette, $rand, $n, $count),
        };

        // A soft overall look, then the same size as the mosaic.
        imagefilter($image, IMG_FILTER_GAUSSIAN_BLUR);
        $scaled = imagescale($image, $size, $size, IMG_BICUBIC);
        imagedestroy($image);

        ob_start();
        imagepng($scaled);
        imagedestroy($scaled);

        return (string) ob_get_clean();
    }

    private static function blobs($image, array $palette, \Closure $rand, int $n, int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            $radius = (int) ($n * (0.18 + $rand() * 0.3));
            self::disc($image, $palette[$i % 3], 0.35 + $rand() * 0.3, (int) ($rand() * $n), (int) ($rand() * $n), $radius);
        }
    }

    private static function horizon($image, array $palette, \Closure $rand, int $n): void
    {
        $line = (int) ($n * (0.55 + $rand() * 0.15));
        self::disc($image, $palette[1], 0.8, (int) ($n * (0.3 + $rand() * 0.4)), $line - (int) ($n * 0.05), (int) ($n * (0.12 + $rand() * 0.08)));
        $ground = imagecolorallocatealpha($image, ...[...self::mix($palette[2], [0, 0, 0], 0.5), 20]);
        imagefilledrectangle($image, 0, $line, $n, $n, $ground);
        for ($i = 0; $i < 3; $i++) {
            self::disc($image, $palette[$i % 3], 0.2, (int) ($rand() * $n), $line, (int) ($n * (0.2 + $rand() * 0.2)));
        }
    }

    private static function rings($image, array $palette, \Closure $rand, int $n, int $count): void
    {
        $cx = (int) ($n * (0.3 + $rand() * 0.4));
        $cy = (int) ($n * (0.3 + $rand() * 0.4));
        for ($i = $count; $i >= 1; $i--) {
            self::disc($image, $palette[$i % 3], 0.25 + 0.1 * ($count - $i) / $count, $cx, $cy, (int) ($n * 0.12 * $i));
        }
    }

    private static function beams($image, array $palette, \Closure $rand, int $n, int $count): void
    {
        $x = (int) ($n * (0.25 + $rand() * 0.5));
        for ($i = 0; $i < $count; $i++) {
            $spread = (int) ($n * (0.04 + $rand() * 0.14));
            $offset = (int) (($rand() - 0.5) * $n * 0.5);
            $color = imagecolorallocatealpha($image, ...[...self::mix($palette[$i % 3], [255, 255, 255], 0.2), 95]);
            imagefilledpolygon($image, [$x, 0, $x + $offset - $spread, $n, $x + $offset + $spread, $n], $color);
        }
    }

    private static function stripes($image, array $palette, \Closure $rand, int $n, int $count): void
    {
        for ($i = 0; $i < $count + 2; $i++) {
            $start = (int) ($rand() * $n * 1.4) - (int) ($n * 0.2);
            $width = (int) ($n * (0.05 + $rand() * 0.14));
            $color = imagecolorallocatealpha($image, ...[...$palette[$i % 3], 60]);
            imagefilledpolygon($image, [$start, 0, $start + $width, 0, $start + $width - $n, $n, $start - $n, $n], $color);
        }
    }

    private static function peaks($image, array $palette, \Closure $rand, int $n): void
    {
        for ($layer = 0; $layer < 3; $layer++) {
            $base = (int) ($n * (0.62 + $layer * 0.12));
            $points = [0, $n, 0, $base];
            for ($x = 0; $x <= $n; $x += (int) ($n / 6)) {
                $points[] = $x;
                $points[] = $base - (int) ($rand() * $n * (0.3 - $layer * 0.07));
            }
            array_push($points, $n, $base, $n, $n);
            $color = imagecolorallocatealpha($image, ...[...self::mix($palette[$layer % 3], [0, 0, 0], 0.25 + $layer * 0.2), 25]);
            imagefilledpolygon($image, $points, $color);
        }
    }

    private static function grid($image, array $palette, \Closure $rand, int $n): void
    {
        $horizon = (int) ($n * 0.5);
        self::disc($image, $palette[1], 0.7, (int) ($n * (0.35 + $rand() * 0.3)), $horizon - (int) ($n * 0.08), (int) ($n * 0.16));
        $line = imagecolorallocatealpha($image, ...[...self::mix($palette[0], [255, 255, 255], 0.4), 40]);
        for ($i = -8; $i <= 8; $i++) {
            imageline($image, (int) ($n / 2 + $i * 6), $horizon, (int) ($n / 2 + $i * $n / 8), $n, $line);
        }
        for ($j = 1; $j <= 6; $j++) {
            $y = (int) ($horizon + ($n - $horizon) * ($j / 6) ** 2);
            imageline($image, 0, $y, $n, $y, $line);
        }
    }

    private static function disc($image, array $rgb, float $opacity, int $x, int $y, int $radius): void
    {
        $alpha = (int) round(127 * (1 - max(0.0, min(1.0, $opacity))));
        imagefilledellipse($image, $x, $y, $radius * 2, $radius * 2, imagecolorallocatealpha($image, $rgb[0], $rgb[1], $rgb[2], $alpha));
    }

    /** @return array{0: int, 1: int, 2: int} */
    private static function rgb(string $hex): array
    {
        $hex = ltrim($hex, '#');

        return [hexdec(substr($hex, 0, 2)), hexdec(substr($hex, 2, 2)), hexdec(substr($hex, 4, 2))];
    }

    /** @return array{0: int, 1: int, 2: int} */
    private static function mix(array $a, array $b, float $t): array
    {
        $t = max(0.0, min(1.0, $t));

        return [(int) round($a[0] + ($b[0] - $a[0]) * $t), (int) round($a[1] + ($b[1] - $a[1]) * $t), (int) round($a[2] + ($b[2] - $a[2]) * $t)];
    }

    /** A small seeded generator (the same numbers on every PHP version, unlike mt_rand's seeding history). */
    private static function random(int $seed): \Closure
    {
        $state = $seed ?: 1;

        return function () use (&$state): float {
            $state = ($state * 1103515245 + 12345) & 0x7FFFFFFF;

            return $state / 0x7FFFFFFF;
        };
    }
}
