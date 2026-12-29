<?php

declare(strict_types=1);

namespace Functional;

use App\Entity\Repository\UnprocessableMediaRepository;
use App\Exception\CannotProcessMediaException;
use App\Flysystem\Adapter\ExtendedAdapterInterface;
use App\Media\MediaProcessor;
use FunctionalTester;
use League\Flysystem\UnableToWriteFile;
use Mockery;
use Symfony\Component\Filesystem\Filesystem;

final class MediaProcessorCest extends CestAbstract
{
    private const string TEST_IMAGE_PATH = '/var/azuracast/www/resources/icon.png';

    /**
     * @before setupComplete
     */
    public function storeUploadThatCannotBeProcessed(FunctionalTester $I): void
    {
        $I->wantTo('Store an uploaded file that cannot be processed, so the file manager lists it with its error.');

        $storageLocation = $this->getTestStation()->media_storage_location;
        $mediaStorageAdapter = $this->getMediaStorageAdapter();

        // The station media directory outlives the test station, so remove the upload earlier runs left behind.
        $mediaStorageAdapter->delete('notes.txt');

        $localPath = $this->getTestStation()->getRadioTempDir() . '/notes.txt';
        new Filesystem()->dumpFile($localPath, 'Not a media file.');

        $I->expectThrowable(
            CannotProcessMediaException::class,
            fn() => $this->di->get(MediaProcessor::class)->processAndUpload($storageLocation, 'notes.txt', $localPath)
        );

        $I->assertTrue($mediaStorageAdapter->fileExists('notes.txt'));
        $I->assertArrayHasKey(
            'notes.txt',
            $this->di->get(UnprocessableMediaRepository::class)->getMtimesByPath($storageLocation)
        );
        $I->assertFileDoesNotExist($localPath);
    }

    /**
     * @before setupComplete
     */
    public function storeUploadedCoverArt(FunctionalTester $I): void
    {
        $I->wantTo('Store an uploaded cover image.');

        $mediaStorageAdapter = $this->getMediaStorageAdapter();

        // The station media directory outlives the test station, so remove the upload earlier runs left behind.
        $mediaStorageAdapter->delete('Album/cover.png');

        $localPath = $this->copyForUpload(self::TEST_IMAGE_PATH);

        $I->assertNull(
            $this->di->get(MediaProcessor::class)->processAndUpload(
                $this->getTestStation()->media_storage_location,
                'Album/cover.png',
                $localPath
            )
        );

        $I->assertTrue($mediaStorageAdapter->fileExists('Album/cover.png'));
        $I->assertFileDoesNotExist($localPath);
    }

    /**
     * @before setupComplete
     */
    public function storeUploadOnceWhenStoringFails(FunctionalTester $I): void
    {
        $I->wantTo('Try storing an upload once and save no media when storing it fails.');

        $storeAttempts = 0;

        $adapter = Mockery::mock(ExtendedAdapterInterface::class);
        $adapter->allows('writeStream')->andReturnUsing(
            function (string $path) use (&$storeAttempts): void {
                $storeAttempts++;

                throw UnableToWriteFile::atLocation($path, 'Storage is unreachable.');
            }
        );

        $localPath = $this->copyForUpload(self::TEST_SONG_PATH);

        $I->expectThrowable(
            UnableToWriteFile::class,
            fn() => $this->makeWithMediaStorageAdapter(MediaProcessor::class, $adapter)->processAndUpload(
                $this->getTestStation()->media_storage_location,
                'unstored.mp3',
                $localPath
            )
        );

        $I->assertSame(1, $storeAttempts);
        $I->assertSame(0, $this->countMediaWithPath('unstored.mp3'));
        $I->assertFileDoesNotExist($localPath);
    }
}
