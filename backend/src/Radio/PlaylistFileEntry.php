<?php

declare(strict_types=1);

namespace App\Radio;

final readonly class PlaylistFileEntry
{
    public function __construct(
        public string $path,
        public ?float $duration = null
    ) {
    }
}
