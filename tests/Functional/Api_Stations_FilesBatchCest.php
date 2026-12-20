<?php

declare(strict_types=1);

namespace Functional;

use FunctionalTester;

final class Api_Stations_FilesBatchCest extends StationFilesCestAbstract
{
    /**
     * @before login
     * @before clearTestFolders
     */
    public function setPlaylistsAddsFilesPastFirstBatch(FunctionalTester $I): void
    {
        $I->wantTo('Add every selected file to a playlist, also past the first batch of 25 files.');

        $paths = [];
        foreach (range(1, 26) as $number) {
            $path = "Batch/song-{$number}.mp3";
            $this->uploadTestSong($path);
            $paths[] = $path;
        }
        sort($paths);

        $playlistId = $this->createPlaylist('Batch Playlist');

        $this->batch($I, 'playlist', [], [
            'files' => $paths,
            'playlists' => [$playlistId],
        ]);

        $I->assertSame($paths, $this->getPlaylistMediaPaths($playlistId));
    }

    protected function getTestFolders(): array
    {
        return ['Batch'];
    }
}
