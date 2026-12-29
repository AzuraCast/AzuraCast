<?php

declare(strict_types=1);

namespace App\Tests\AutoDJ\Scenario;

use App\Tests\AutoDJ\Scenario\Enums\ExpectQueueMode;
use App\Utilities\Types;

/**
 * Describes the next track the QueueBuilder should select
 */
final class ExpectQueue
{
    /**
     * @param string[] $mediaAnyOf Keyed by media ref
     * @param ?string[] $playlistChainRefs Playlist refs from root to direct
     * @param ?list<ExpectQueue> $entries Per-entry expectations for a multi-entry build; also asserts the entry count
     * @param ?float $duration Queue row duration in seconds
     * @param ?string $customUri Queue row URI of a remote URL entry
     */
    public function __construct(
        public readonly ExpectQueueMode $mode,
        public readonly bool $interrupting,
        public readonly ?string $playlistRef,
        public readonly ?string $mediaRef,
        public readonly array $mediaAnyOf,
        public readonly bool $distinct,
        public readonly ?bool $fromRequest,
        public readonly ?array $playlistChainRefs = null,
        public readonly ?array $entries = null,
        public readonly ?float $duration = null,
        public readonly ?string $customUri = null,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $mode = Types::stringOrNull($data['mode'] ?? null);

        return new self(
            mode: ExpectQueueMode::tryFrom($mode ?? '') ?? ExpectQueueMode::Exact,
            interrupting: Types::bool($data['interrupting'] ?? false),
            playlistRef: Types::stringOrNull($data['playlist_ref'] ?? null),
            mediaRef: Types::stringOrNull($data['media_ref'] ?? null),
            mediaAnyOf: array_map(
                static fn(mixed $ref): string => Types::string($ref),
                Types::array($data['media_any_of'] ?? [])
            ),
            distinct: Types::bool($data['distinct'] ?? false),
            fromRequest: array_key_exists('from_request', $data)
                ? Types::bool($data['from_request'])
                : null,
            playlistChainRefs: array_key_exists('playlist_chain_refs', $data)
                ? array_map(
                    static fn(mixed $ref): string => Types::string($ref),
                    Types::array($data['playlist_chain_refs'])
                )
                : null,
            entries: array_key_exists('entries', $data)
                ? array_map(
                    static fn(mixed $entry): self => self::fromArray(Types::array($entry)),
                    array_values(Types::array($data['entries']))
                )
                : null,
            duration: Types::floatOrNull($data['duration'] ?? null),
            customUri: Types::stringOrNull($data['custom_uri'] ?? null),
        );
    }
}
