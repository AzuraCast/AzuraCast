<?php

declare(strict_types=1);

namespace App\Radio;

use App\Utilities\Types;

final class PlaylistParser
{
    private const string BYTE_ORDER_MARK = "\xEF\xBB\xBF";

    /**
     * @return string[]
     */
    public static function getSongs(string $playlistRaw): array
    {
        return array_map(
            static fn(PlaylistFileEntry $entry): string => $entry->path,
            self::getEntries($playlistRaw)
        );
    }

    /**
     * @return list<PlaylistFileEntry>
     */
    public static function getEntries(string $playlistRaw): array
    {
        $playlistRaw = self::removeByteOrderMark($playlistRaw);

        return str_starts_with($playlistRaw, '[playlist]')
            ? self::getPlsEntries($playlistRaw)
            : self::getM3uEntries($playlistRaw);
    }

    private static function removeByteOrderMark(string $playlistRaw): string
    {
        return str_starts_with($playlistRaw, self::BYTE_ORDER_MARK)
            ? substr($playlistRaw, strlen(self::BYTE_ORDER_MARK))
            : $playlistRaw;
    }

    /**
     * @return list<PlaylistFileEntry>
     */
    private static function getPlsEntries(string $playlistRaw): array
    {
        $parsedPlaylist = (array) parse_ini_string($playlistRaw, true, INI_SCANNER_RAW);
        $section = array_change_key_case(Types::array($parsedPlaylist['playlist'] ?? []));

        $entries = [];
        foreach ($section as $key => $value) {
            if (preg_match('/^file(\d+)$/', (string) $key, $matches) !== 1) {
                continue;
            }

            $path = trim(Types::string($value));
            if ($path === '') {
                continue;
            }

            $entryNumber = (int) $matches[1];
            $entries[$entryNumber] = new PlaylistFileEntry(
                $path,
                self::getPositiveDuration($section["length{$entryNumber}"] ?? null)
            );
        }

        ksort($entries);
        return array_values($entries);
    }

    /**
     * @return list<PlaylistFileEntry>
     */
    private static function getM3uEntries(string $playlistRaw): array
    {
        $lines = self::getNonEmptyLines($playlistRaw);

        $entries = [];
        foreach ($lines as $index => $line) {
            if (!str_starts_with($line, '#')) {
                $entries[] = new PlaylistFileEntry(
                    $line,
                    self::getExtinfDurationBefore($lines, $index)
                );
            }
        }

        return $entries;
    }

    /**
     * @return list<string>
     */
    private static function getNonEmptyLines(string $playlistRaw): array
    {
        // Supports Windows, Linux/Unix and old Mac line endings.
        $lines = preg_split("/[\r\n]+/", $playlistRaw, -1, PREG_SPLIT_NO_EMPTY);
        if ($lines === false) {
            return [];
        }

        return array_values(
            array_filter(
                array_map('trim', $lines),
                static fn(string $line): bool => $line !== ''
            )
        );
    }

    /**
     * @param list<string> $lines
     */
    private static function getExtinfDurationBefore(array $lines, int $entryIndex): ?float
    {
        // #EXTINF precedes its entry, possibly with other # lines in between.
        for ($index = $entryIndex - 1; $index >= 0 && str_starts_with($lines[$index], '#'); $index--) {
            if (preg_match('/^#EXTINF:\s*(-?\d+(?:\.\d+)?)/i', $lines[$index], $matches) === 1) {
                return self::getPositiveDuration($matches[1]);
            }
        }

        return null;
    }

    private static function getPositiveDuration(mixed $duration): ?float
    {
        $seconds = Types::floatOrNull($duration);

        return ($seconds !== null && $seconds > 0)
            ? $seconds
            : null;
    }
}
