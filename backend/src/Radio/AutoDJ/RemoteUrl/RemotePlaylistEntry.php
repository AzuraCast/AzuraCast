<?php

declare(strict_types=1);

namespace App\Radio\AutoDJ\RemoteUrl;

final readonly class RemotePlaylistEntry
{
    public function __construct(
        public string $url,
        public ?float $duration = null
    ) {
    }
}
