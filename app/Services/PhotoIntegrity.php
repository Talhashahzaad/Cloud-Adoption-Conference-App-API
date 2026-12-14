<?php

namespace App\Services;

final class PhotoIntegrity
{
    public static function valid(string $bytes): bool
    {
        $jpeg = str_starts_with($bytes, "\xff\xd8");
        $complete = match (true) {
            $jpeg => str_ends_with($bytes, "\xff\xd9"),
            str_starts_with($bytes, "\x89PNG\r\n\x1a\n") => self::png($bytes),
            substr($bytes, 0, 4) === 'RIFF' && substr($bytes, 8, 4) === 'WEBP' => self::webp($bytes),
            default => false,
        };
        if (!$complete) {
            return false;
        }

        // GD may silently recover damaged JPEG scan data with its default setting.
        $warning = false;
        $previous = false;
        set_error_handler(static function () use (&$warning): bool {
            $warning = true;

            return true;
        }, E_WARNING);
        try {
            if ($jpeg && function_exists('ini_set')) {
                $previous = ini_set('gd.jpeg_ignore_warning', '0');
            }
            $image = imagecreatefromstring($bytes);

            return $image !== false && !$warning;
        } catch (\ValueError) {
            return false;
        } finally {
            if ($previous !== false) {
                ini_set('gd.jpeg_ignore_warning', $previous);
            }
            restore_error_handler();
        }
    }

    private static function png(string $bytes): bool
    {
        $size = strlen($bytes);
        for ($at = 8; $at + 12 <= $size; $at += 12 + $length) {
            $length = unpack('N', $bytes, $at)[1];
            if ($length > $size - $at - 12) {
                return false;
            }
            $crc = hash('crc32b', substr($bytes, $at + 4, 4 + $length), true);
            if ($crc !== substr($bytes, $at + 8 + $length, 4)) {
                return false;
            }
            if (substr($bytes, $at + 4, 4) === 'IEND') {
                return $length === 0 && $at + 12 === $size;
            }
        }

        return false;
    }

    private static function webp(string $bytes): bool
    {
        $size = strlen($bytes);
        if (unpack('V', $bytes, 4)[1] !== $size - 8) {
            return false;
        }
        $images = 0;
        $at = 12;
        while ($at + 8 <= $size) {
            $type = substr($bytes, $at, 4);
            $length = unpack('V', $bytes, $at + 4)[1];
            if ($length > $size - $at - 8 || $type === 'ANIM' || $type === 'ANMF') {
                return false;
            }
            if ($type === 'VP8 ' || $type === 'VP8L') {
                $images++;
            }
            $at += 8 + $length + ($length % 2);
        }

        return $at === $size && $images === 1;
    }
}
