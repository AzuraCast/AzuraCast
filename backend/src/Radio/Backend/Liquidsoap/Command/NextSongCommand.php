<?php

declare(strict_types=1);

namespace App\Radio\Backend\Liquidsoap\Command;

use App\Entity\Station;
use App\Radio\AutoDJ\Annotations;

final class NextSongCommand extends AbstractCommand
{
    public function __construct(
        private readonly Annotations $annotations
    ) {
    }

    protected function doRun(
        Station $station,
        bool $asAutoDj = false,
        array $payload = []
    ): array {
        $event = $this->annotations->annotateNextSong($station, $asAutoDj);

        return [
            'uri' => $event->buildAnnotations(),
            'is_remote' => $event->getQueue()?->is_remote === true,
        ];
    }
}
