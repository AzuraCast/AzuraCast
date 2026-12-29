<?php

declare(strict_types=1);

namespace Functional;

use App\Entity\Repository\StationPlaylistMediaRepository;
use App\Entity\Repository\StorageLocationRepository;
use App\Entity\StationMedia;
use App\Entity\StationPlaylist;
use App\Entity\StationPlaylistMedia;
use App\Flysystem\Adapter\ExtendedAdapterInterface;
use App\Media\MediaProcessor;
use App\Sync\Task\CheckMediaTask;
use FunctionalTester;
use Generator;
use League\Flysystem\Config;
use League\Flysystem\UnableToCheckFileExistence;
use Mockery;
use RuntimeException;

final class CheckMediaTaskCest extends CestAbstract
{
    /**
     * @before setupComplete
     */
    public function syncFileSizeOfUnchangedMedia(FunctionalTester $I): void
    {
        $I->wantTo('Sync the stored file size of unchanged media without reprocessing it.');

        $mediaId = $this->uploadTestSong()->id;

        // Simulate media that was processed before file sizes were tracked.
        $this->em->createQuery(
            <<<'DQL'
                UPDATE App\Entity\StationMedia sm
                SET sm.size = 0
                WHERE sm.id = :id
            DQL
        )->setParameter('id', $mediaId)
            ->execute();

        $this->di->get(CheckMediaTask::class)->importMusic(
            $this->getTestStation()->media_storage_location
        );

        $this->em->clear();
        $media = $this->em->find(StationMedia::class, $mediaId);

        $I->assertSame((int) filesize(self::TEST_SONG_PATH), $media?->size);
    }

    /**
     * @before setupComplete
     */
    public function removeMediaOfDeletedFile(FunctionalTester $I): void
    {
        $I->wantTo('Remove the media of a deleted file while other music files remain.');

        $keptMediaId = $this->uploadTestSong('kept.mp3')->id;
        $deletedMedia = $this->uploadTestSong('deleted.mp3');
        $deletedMediaId = $deletedMedia->id;

        $this->di->get(StorageLocationRepository::class)
            ->getAdapter($this->getTestStation()->media_storage_location)
            ->getFilesystem()
            ->delete($deletedMedia->path);

        $this->di->get(CheckMediaTask::class)->importMusic($this->getTestStation()->media_storage_location);

        $this->em->clear();

        $I->assertNotNull($this->em->find(StationMedia::class, $keptMediaId));
        $I->assertNull($this->em->find(StationMedia::class, $deletedMediaId));
    }

    /**
     * @before setupComplete
     */
    public function keepMediaWhenStorageListsNoFiles(FunctionalTester $I): void
    {
        $I->wantTo('Keep media and playlist links while the media storage shows no files.');

        $mediaId = $this->uploadTestSongToPlaylist()->id;

        $checkMediaTask = $this->di->get(CheckMediaTask::class);
        $checkMediaTask->importMusic($this->getTestStation()->media_storage_location);

        $storageUsed = $this->getTestStation()->media_storage_location->storageUsedBytes;
        $I->assertTrue($storageUsed->isPositive());

        $this->withMediaStorageUnmounted(
            fn() => $checkMediaTask->importMusic($this->getTestStation()->media_storage_location)
        );

        $this->em->clear();

        $I->assertNotNull($this->em->find(StationMedia::class, $mediaId));
        $I->assertSame(
            1,
            $this->em->getRepository(StationPlaylistMedia::class)->count(['media' => $mediaId])
        );
        $I->assertSame(
            (string) $storageUsed,
            (string) $this->getTestStation()->media_storage_location->storageUsedBytes
        );
    }

    /**
     * @before setupComplete
     */
    public function removeMediaOfEmptyStorageWhenAllowed(FunctionalTester $I): void
    {
        $I->wantTo('Remove media and playlist links of an empty media storage when an empty storage is allowed.');

        $mediaId = $this->uploadTestSongToPlaylist()->id;

        $this->withMediaStorageUnmounted(
            fn() => $this->di->get(CheckMediaTask::class)->importMusic(
                $this->getTestStation()->media_storage_location,
                allowEmptyStorage: true
            )
        );

        $this->em->clear();

        $I->assertNull($this->em->find(StationMedia::class, $mediaId));
        $I->assertSame(
            0,
            $this->em->getRepository(StationPlaylistMedia::class)->count(['media' => $mediaId])
        );
    }

    /**
     * @before setupComplete
     */
    public function resetStorageUsedOfEmptyStorage(FunctionalTester $I): void
    {
        $I->wantTo('Reset the storage usage of an empty media storage without media.');

        $this->em->createQuery(
            <<<'DQL'
                UPDATE App\Entity\StorageLocation sl
                SET sl.storageUsedRaw = 1024
                WHERE sl.id = :id
            DQL
        )->setParameter('id', $this->getTestStation()->media_storage_location->id)
            ->execute();

        $this->em->clear();

        $I->assertSame('1024', (string) $this->getTestStation()->media_storage_location->storageUsedBytes);

        $this->withMediaStorageUnmounted(
            fn() => $this->di->get(CheckMediaTask::class)->importMusic(
                $this->getTestStation()->media_storage_location
            )
        );

        $this->em->clear();

        $I->assertSame('0', (string) $this->getTestStation()->media_storage_location->storageUsedBytes);
    }

    /**
     * @before setupComplete
     */
    public function keepMediaWhenListingFails(FunctionalTester $I): void
    {
        $I->wantTo('Skip a media storage without deleting media when listing it fails.');

        $mediaId = $this->uploadTestSong()->id;

        $failingAdapter = Mockery::mock(ExtendedAdapterInterface::class);
        $failingAdapter->allows('listContents')->andReturn(self::failingListing());

        $I->assertNull(
            $this->makeWithMediaStorageAdapter(CheckMediaTask::class, $failingAdapter)->importMusic(
                $this->getTestStation()->media_storage_location
            )
        );

        $this->em->clear();

        $I->assertNotNull($this->em->find(StationMedia::class, $mediaId));
    }

    /**
     * @before setupComplete
     */
    public function keepMediaWhenCheckingItsFileFails(FunctionalTester $I): void
    {
        $I->wantTo('Keep the media of an unlisted file and finish the media sync when checking that file fails.');

        $this->uploadTestSong('kept.mp3');
        $uncheckedMedia = $this->uploadTestSong('unchecked.mp3');
        $uncheckedMediaId = $uncheckedMedia->id;

        $mediaStorageAdapter = $this->getMediaStorageAdapter();
        $mediaStorageAdapter->delete($uncheckedMedia->path);

        $adapter = Mockery::mock(ExtendedAdapterInterface::class);
        $adapter->allows('listContents')->andReturnUsing(
            fn(string $path, bool $deep) => $mediaStorageAdapter->listContents($path, $deep)
        );
        $adapter->allows('fileExists')->andThrow(UnableToCheckFileExistence::forLocation($uncheckedMedia->path));

        $I->assertSame(
            1,
            $this->makeWithMediaStorageAdapter(CheckMediaTask::class, $adapter)->importMusic(
                $this->getTestStation()->media_storage_location
            )['skipped'] ?? null
        );

        $this->em->clear();

        $I->assertNotNull($this->em->find(StationMedia::class, $uncheckedMediaId));
    }

    /**
     * @before setupComplete
     */
    public function keepMediaUploadedWhileListingStorage(FunctionalTester $I): void
    {
        $I->wantTo('Keep the media of a file uploaded after the media sync listed the storage.');

        $this->uploadTestSong('kept.mp3');

        $storageLocation = $this->getTestStation()->media_storage_location;
        $mediaStorageAdapter = $this->getMediaStorageAdapter();
        $uploadedMediaId = null;

        // The station media directory outlives the test station, so remove the upload earlier runs left behind.
        $mediaStorageAdapter->delete('uploaded.mp3');

        $adapter = Mockery::mock(ExtendedAdapterInterface::class);
        $adapter->allows('listContents')->andReturnUsing(
            function (string $path, bool $deep) use ($mediaStorageAdapter, $storageLocation, &$uploadedMediaId) {
                yield from $mediaStorageAdapter->listContents($path, $deep);

                // Upload once the storage is listed, before the sync checks the existing media.
                $uploadedMediaId ??= $this->di->get(MediaProcessor::class)->processAndUpload(
                    $storageLocation,
                    'uploaded.mp3',
                    $this->copyForUpload(self::TEST_SONG_PATH)
                )?->id;
            }
        );
        $adapter->allows('fileExists')->andReturnUsing(
            fn(string $path) => $mediaStorageAdapter->fileExists($path)
        );

        $I->assertSame(
            1,
            $this->makeWithMediaStorageAdapter(CheckMediaTask::class, $adapter)->importMusic(
                $storageLocation
            )['skipped'] ?? null
        );

        $this->em->clear();

        $I->assertNotNull($uploadedMediaId);
        $I->assertNotNull($this->em->find(StationMedia::class, $uploadedMediaId));
    }

    /**
     * @before setupComplete
     */
    public function storeUploadedFileBeforeSavingItsMedia(FunctionalTester $I): void
    {
        $I->wantTo('Store an uploaded file before saving its media, as the media sync removes media without a file.');

        $mediaStorageAdapter = $this->getMediaStorageAdapter();
        $savedWhileStoring = null;

        $adapter = Mockery::mock(ExtendedAdapterInterface::class);
        $adapter->allows('writeStream')->andReturnUsing(
            function (string $path, $contents, Config $config) use ($mediaStorageAdapter, &$savedWhileStoring): void {
                $savedWhileStoring = $this->countMediaWithPath($path);

                $mediaStorageAdapter->writeStream($path, $contents, $config);
            }
        );

        $this->makeWithMediaStorageAdapter(MediaProcessor::class, $adapter)->processAndUpload(
            $this->getTestStation()->media_storage_location,
            'uploaded.mp3',
            $this->copyForUpload(self::TEST_SONG_PATH)
        );

        $I->assertSame(0, $savedWhileStoring);
        $I->assertSame(1, $this->countMediaWithPath('uploaded.mp3'));
    }

    private function uploadTestSongToPlaylist(): StationMedia
    {
        $media = $this->uploadTestSong();

        $playlist = new StationPlaylist($this->getTestStation());
        $playlist->name = 'Rotation';
        $this->em->persist($playlist);
        $this->em->flush();

        $this->di->get(StationPlaylistMediaRepository::class)->addMediaToPlaylist($media, $playlist);
        $this->em->flush();

        return $media;
    }

    private static function failingListing(): Generator
    {
        yield from [];

        throw new RuntimeException('Transport endpoint is not connected');
    }
}
