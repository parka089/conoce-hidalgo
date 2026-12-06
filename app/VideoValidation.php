<?php

namespace App;

final class VideoValidation
{
    public static function durationInSeconds(string $path): ?float
    {
        $duration = self::probeWithFfprobe($path);
        if ($duration !== null) {
            return $duration;
        }

        $content = @file_get_contents($path);
        if (!is_string($content) || $content === '') {
            return null;
        }

        $mvhdPosition = strpos($content, 'mvhd');
        if ($mvhdPosition !== false) {
            $payload = $mvhdPosition + 4;
            if ($payload + 24 > strlen($content)) {
                return null;
            }

            $version = ord($content[$payload]);
            if ($version === 0 && $payload + 20 <= strlen($content)) {
                $timescale = self::readUint32($content, $payload + 12);
                $duration = self::readUint32($content, $payload + 16);
                return $timescale > 0 ? $duration / $timescale : null;
            }

            if ($version === 1 && $payload + 32 <= strlen($content)) {
                $timescale = self::readUint32($content, $payload + 20);
                $duration = self::readUint64($content, $payload + 24);
                return $timescale > 0 ? $duration / $timescale : null;
            }
        }

        $durationPosition = strpos($content, "\x44\x89");
        if ($durationPosition !== false) {
            $sizeMarkerPosition = $durationPosition + 2;
            if ($sizeMarkerPosition < strlen($content)) {
                $sizeMarker = ord($content[$sizeMarkerPosition]);
                if ($sizeMarker === 0x88 && $sizeMarkerPosition + 9 <= strlen($content)) {
                    $durationBytes = substr($content, $sizeMarkerPosition + 1, 8);
                    $duration = unpack('Gduration', $durationBytes)['duration'] ?? null;
                    return is_float($duration) ? $duration : null;
                }
                if ($sizeMarker === 0x84 && $sizeMarkerPosition + 5 <= strlen($content)) {
                    $durationBytes = substr($content, $sizeMarkerPosition + 1, 4);
                    $duration = unpack('Gduration', str_pad($durationBytes, 8, "\x00", STR_PAD_RIGHT))['duration'] ?? null;
                    return is_float($duration) ? $duration : null;
                }
            }
        }

        return null;
    }

    public static function isValidDuration(string $path, float $maximumSeconds = 60.0): bool
    {
        $duration = self::durationInSeconds($path);
        return $duration !== null && $duration <= $maximumSeconds + 0.05;
    }

    private static function probeWithFfprobe(string $path): ?float
    {
        if (!function_exists('shell_exec')) {
            return null;
        }

        $isWindows = PHP_OS_FAMILY === 'Windows';
        $nullDevice = $isWindows ? 'NUL' : '/dev/null';
        $locator = $isWindows ? 'where.exe ' : 'command -v ';
        $candidates = $isWindows
            ? [
                'ffprobe',
                'C:\\ffmpeg\\bin\\ffprobe.exe',
                'C:\\Program Files\\ffmpeg\\bin\\ffprobe.exe',
                'C:\\xampp\\ffmpeg\\bin\\ffprobe.exe',
            ]
            : [
                'ffprobe',
                '/usr/bin/ffprobe',
                '/usr/local/bin/ffprobe',
            ];
        $ffprobe = null;
        foreach ($candidates as $candidate) {
            $probePath = @shell_exec($locator . escapeshellarg($candidate) . ' 2>' . $nullDevice);
            if (is_string($probePath) && trim($probePath) !== '') {
                $ffprobe = trim(preg_split('/\R/', $probePath)[0]);
                break;
            }
            if (is_file($candidate) && ($isWindows || is_executable($candidate))) {
                $ffprobe = $candidate;
                break;
            }
        }

        if ($ffprobe === null) {
            return null;
        }

        $output = @shell_exec(escapeshellarg($ffprobe) . ' -v error -show_entries format=duration -of default=noprint_wrappers=1:nokey=1 ' . escapeshellarg($path) . ' 2>' . $nullDevice);
        if (!is_string($output) || !is_numeric(trim($output))) {
            return null;
        }

        return (float) trim($output);
    }

    private static function readUint32(string $content, int $offset): int
    {
        return unpack('Nvalue', substr($content, $offset, 4))['value'];
    }

    private static function readUint64(string $content, int $offset): float
    {
        $high = self::readUint32($content, $offset);
        $low = self::readUint32($content, $offset + 4);
        return ($high * 4294967296) + $low;
    }
}
