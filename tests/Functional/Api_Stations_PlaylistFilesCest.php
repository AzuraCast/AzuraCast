<?php

declare(strict_types=1);

namespace Functional;

use App\Entity\StationPlaylist;
use App\Radio\Backend\Liquidsoap\PlaylistFileWriter;
use App\Utilities\File;
use FunctionalTester;
use League\Csv\Writer;
use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;

final class Api_Stations_PlaylistFilesCest extends StationFilesCestAbstract
{
    /**
     * @before login
     * @before clearTestFolders
     * @before clearPlaylistFiles
     */
    public function uploadIntoPlaylistFolderRewritesPlaylistFile(FunctionalTester $I): void
    {
        $I->wantTo('Rewrite the playlist file when a file is uploaded into a folder assigned to the playlist.');

        $this->getMediaFilesystem()->createDirectory('Shows/news');
        $playlistId = $this->linkFolderToNewPlaylist('Shows/news');

        $this->upload($I, 'Shows/news');
        $I->seeResponseCodeIsSuccessful();

        $I->assertSame(['Shows/news/test.mp3'], $this->getPlaylistFileMediaPaths($playlistId));
    }

    /**
     * @before login
     * @before clearTestFolders
     * @before clearPlaylistFiles
     */
    public function uploadWhileViewingPlaylistRewritesPlaylistFile(FunctionalTester $I): void
    {
        $I->wantTo('Rewrite the playlist file when a file is uploaded while viewing the playlist.');

        $playlistId = $this->createPlaylist('Weekly News');

        $this->upload($I, 'Shows', "playlist:{$playlistId}");
        $I->seeResponseCodeIsSuccessful();

        $I->assertSame(['Shows/test.mp3'], $this->getPlaylistFileMediaPaths($playlistId));
    }

    /**
     * @before login
     * @before clearTestFolders
     * @before clearPlaylistFiles
     */
    public function bulkMediaImportRewritesPlaylistFile(FunctionalTester $I): void
    {
        $I->wantTo('Rewrite the playlist file when a bulk media CSV assigns a file to the playlist.');

        $this->uploadTestSong('Shows/test.mp3');
        $playlistId = $this->createPlaylist('Weekly News');

        $csv = Writer::fromString();
        $csv->insertAll([
            ['path', 'playlists'],
            ['Shows/test.mp3', 'Weekly News'],
        ]);

        $I->sendPost(
            "/api/station/{$this->getTestStation()->id}/files/bulk",
            [],
            ['file' => $this->writeTempFile('bulk_media.csv', $csv->toString())]
        );
        $I->seeResponseCodeIsSuccessful();

        $I->assertSame(['Shows/test.mp3'], $this->getPlaylistFileMediaPaths($playlistId));
    }

    /**
     * @before login
     * @before clearTestFolders
     * @before clearPlaylistFiles
     */
    public function playlistImportRewritesPlaylistFile(FunctionalTester $I): void
    {
        $I->wantTo('Rewrite the playlist file when an imported M3U file adds a file to the playlist.');

        $this->uploadTestSong('Shows/test.mp3');
        $playlistId = $this->createPlaylist('Weekly News');

        $I->sendPost(
            "/api/station/{$this->getTestStation()->id}/playlist/{$playlistId}/import",
            [],
            ['playlist_file' => $this->writeTempFile('import.m3u', 'Shows/test.mp3')]
        );
        $I->seeResponseCodeIsSuccessful();

        $I->assertSame(['Shows/test.mp3'], $this->getPlaylistFileMediaPaths($playlistId));
    }

    /**
     * @before login
     * @before clearTestFolders
     * @before clearPlaylistFiles
     */
    public function applyPlaylistToFolderRewritesPlaylistFile(FunctionalTester $I): void
    {
        $I->wantTo('Rewrite the playlist file when the playlist is applied to a folder.');

        $this->uploadTestSong('Shows/news/test.mp3');
        $playlistId = $this->createPlaylist('Weekly News');

        $I->haveHttpHeader('Content-Type', 'application/json');
        $I->sendPut(
            "/api/station/{$this->getTestStation()->id}/playlist/{$playlistId}/apply-to",
            [
                'directories' => ['Shows/news'],
                'copyPlaylist' => false,
            ]
        );
        $I->seeResponseCodeIsSuccessful();

        $I->assertSame(['Shows/news/test.mp3'], $this->getPlaylistFileMediaPaths($playlistId));
    }

    protected function getTestFolders(): array
    {
        return ['Shows'];
    }

    /**
     * The station directory outlives the test station, so remove the playlist files earlier runs left behind.
     */
    protected function clearPlaylistFiles(): void
    {
        (new Filesystem())->remove($this->getTestStation()->getRadioPlaylistsDir());
    }

    /**
     * @return string[]
     */
    private function getPlaylistFileMediaPaths(int $playlistId): array
    {
        $playlist = $this->em->find(StationPlaylist::class, $playlistId);
        if ($playlist === null) {
            throw new RuntimeException("Playlist {$playlistId} not found.");
        }

        $fsUtils = new Filesystem();
        $playlistFilePath = PlaylistFileWriter::getPlaylistFilePath($playlist);
        if (!$fsUtils->exists($playlistFilePath)) {
            return [];
        }

        $lines = array_filter(explode("\n", $fsUtils->readFile($playlistFilePath)));

        return array_values(array_map(
            static fn(string $line) => (string) preg_replace('/^.*media:/', '', $line),
            $lines
        ));
    }

    private function writeTempFile(string $fileName, string $contents): string
    {
        $path = File::generateTempPath($fileName);
        (new Filesystem())->dumpFile($path, $contents);

        return $path;
    }
}
