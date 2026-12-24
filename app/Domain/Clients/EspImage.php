<?php

namespace App\Domain\Clients;

/**
 * Is a file an ESP32 app image that can go in an OTA slot of a given chip? Read from the image itself (esp-idf
 * `esp_app_format.h`): the 24-byte header, the app description behind it and the SHA-256 at the end. The ESP32 checks
 * the image again before it boots it; this refuses the usual mistakes at the upload instead of on every device.
 */
final class EspImage
{
    /** esp_chip_id_t */
    public const CHIPS = [
        'esp32' => 0x0000, 'esp32s2' => 0x0002, 'esp32c3' => 0x0005, 'esp32s3' => 0x0009, 'esp32c2' => 0x000C,
        'esp32c6' => 0x000D, 'esp32h2' => 0x0010, 'esp32p4' => 0x0012, 'esp32c61' => 0x0014, 'esp32c5' => 0x0017,
    ];

    private const IMAGE_MAGIC = 0xE9;

    /** First word of esp_app_desc_t, 32 bytes in: only an app has it, not a bootloader or a merged full-flash image. */
    private const APP_MAGIC = 0xABCD5432;

    private const HASH_BYTES = 32;

    /** Why the file cannot be flashed over the air on this chip, or null when it can. */
    public static function problem(string $path, string $chip): ?string
    {
        $size = (int) filesize($path);
        $head = (string) file_get_contents($path, length: 36);
        if (strlen($head) < 36 || ord($head[0]) !== self::IMAGE_MAGIC) {
            return 'This is not an ESP32 firmware image.';
        }

        if (unpack('V', $head, 32)[1] !== self::APP_MAGIC) {
            return 'This is not an app image: upload firmware.bin, not the bootloader or a merged full-flash image.';
        }

        $id = unpack('v', $head, 12)[1];
        if ($id !== self::CHIPS[$chip]) {
            return 'This firmware is built for '.(array_search($id, self::CHIPS, true) ?: "chip {$id}").", not for {$chip}.";
        }

        // hash_appended: the SHA-256 of everything before it closes the file, so a cut-off file shows.
        if (ord($head[23]) !== 1 || $size <= 36 + self::HASH_BYTES) {
            return 'This firmware image has no checksum at its end; build it with esptool\'s default settings.';
        }
        $context = hash_init('sha256');
        $stream = fopen($path, 'rb');
        hash_update_stream($context, $stream, $size - self::HASH_BYTES);
        $expected = stream_get_contents($stream);
        fclose($stream);

        return hash_equals(hash_final($context, true), (string) $expected) ? null : 'This firmware image is damaged or incomplete (its checksum does not match).';
    }
}
