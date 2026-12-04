<?php

declare(strict_types=1);

namespace App\Radio\AutoDJ\RemoteUrl;

use App\Container\LoggerAwareTrait;
use App\Entity\StationPlaylist;
use App\Entity\StationQueue;
use App\Exception\RemoteUrlUnavailableException;
use App\Radio\PlaylistFileEntry;
use App\Radio\PlaylistParser;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use InvalidArgumentException;
use Psr\Http\Message\UriInterface;
use Psr\SimpleCache\CacheInterface;

final class RemotePlaylistEntryProvider
{
    use LoggerAwareTrait;

    /** Set to cover the gap between two weekly schedule blocks. */
    private const int CACHE_TTL_SECONDS = 60 * 60 * 24 * 8;

    public function __construct(
        private readonly CacheInterface $cache,
        private readonly RemoteUrlResolver $remoteUrlResolver
    ) {
    }

    /**
     * Refetches the playlist when all entries are consumed
     *
     * @throws RemoteUrlUnavailableException
     */
    public function consumeNextEntry(StationPlaylist $playlist): RemotePlaylistEntry
    {
        $cacheKey = $this->getCacheKey($playlist);

        $entries = $this->getCachedEntries($cacheKey) ?? $this->fetchEntries($playlist);
        $nextEntry = array_shift($entries);

        $this->cache->set($cacheKey, $entries, self::CACHE_TTL_SECONDS);

        return $nextEntry;
    }

    /**
     * @return non-empty-list<RemotePlaylistEntry>
     *
     * @throws RemoteUrlUnavailableException
     */
    public function reload(StationPlaylist $playlist): array
    {
        $entries = $this->fetchEntries($playlist);

        $this->cache->set($this->getCacheKey($playlist), $entries, self::CACHE_TTL_SECONDS);

        return $entries;
    }

    private function getCacheKey(StationPlaylist $playlist): string
    {
        $urlHash = md5((string) $playlist->remote_url);

        return "remote_playlist_entries.{$playlist->id}.{$urlHash}";
    }

    /**
     * @return non-empty-list<RemotePlaylistEntry>|null
     */
    private function getCachedEntries(string $cacheKey): ?array
    {
        $cachedEntries = $this->cache->get($cacheKey);
        if (!is_array($cachedEntries)) {
            return null;
        }

        $entries = array_values(
            array_filter(
                $cachedEntries,
                static fn(mixed $entry): bool => $entry instanceof RemotePlaylistEntry
            )
        );

        return ($entries === []) ? null : $entries;
    }

    /**
     * @return non-empty-list<RemotePlaylistEntry>
     *
     * @throws RemoteUrlUnavailableException
     */
    private function fetchEntries(StationPlaylist $playlist): array
    {
        $playlistUrl = $this->remoteUrlResolver->resolveFinalUrl((string) $playlist->remote_url);
        $playlistBody = $this->remoteUrlResolver->fetchPlaylistBody($playlistUrl);

        // An HLS playlist is one stream, which ffmpeg reads segment by segment.
        if (str_contains($playlistBody, '#EXT-X-')) {
            return [new RemotePlaylistEntry($playlistUrl)];
        }

        $entries = $this->getPlayableEntries($playlistUrl, PlaylistParser::getEntries($playlistBody));
        if ($entries === []) {
            throw new RemoteUrlUnavailableException("The remote playlist \"{$playlistUrl}\" has no playable entries.");
        }

        return $entries;
    }

    /**
     * @param list<PlaylistFileEntry> $parsedEntries
     *
     * @return list<RemotePlaylistEntry>
     */
    private function getPlayableEntries(string $playlistUrl, array $parsedEntries): array
    {
        $playlistUri = new Uri($playlistUrl);

        $entries = array_values(
            array_filter(
                array_map(
                    fn(PlaylistFileEntry $entry): ?RemotePlaylistEntry => $this->resolveEntry($playlistUri, $entry),
                    $parsedEntries
                )
            )
        );

        $droppedCount = count($parsedEntries) - count($entries);
        if ($droppedCount > 0) {
            $this->logger->notice(
                'Skipped remote playlist entries that are no valid http(s) URLs or too long.',
                [
                    'playlist_url' => $playlistUrl,
                    'skipped_entries' => $droppedCount,
                    'max_url_length' => StationQueue::AUTODJ_CUSTOM_URI_MAX_LENGTH,
                ]
            );
        }

        return $entries;
    }

    private function resolveEntry(UriInterface $playlistUri, PlaylistFileEntry $entry): ?RemotePlaylistEntry
    {
        try {
            $resolvedUrl = (string) UriResolver::resolve($playlistUri, new Uri($entry->path));
        } catch (InvalidArgumentException) {
            return null;
        }

        // Guzzle keeps "'" unencoded, but the remote URL check rejects it.
        $entryUrl = str_replace("'", '%27', $resolvedUrl);

        if (
            strlen($entryUrl) > StationQueue::AUTODJ_CUSTOM_URI_MAX_LENGTH
            || !StationPlaylist::isValidRemoteUrl($entryUrl)
        ) {
            return null;
        }

        return new RemotePlaylistEntry($entryUrl, $entry->duration);
    }
}
