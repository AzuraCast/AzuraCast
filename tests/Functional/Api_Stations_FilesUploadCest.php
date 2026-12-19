<?php

declare(strict_types=1);

namespace Functional;

use FunctionalTester;

final class Api_Stations_FilesUploadCest extends StationFilesCestAbstract
{
    private const string NOT_MEDIA_CONTENTS = 'This is a plain text file, not audio.';

    protected function getTestFolders(): array
    {
        return ['Uploads'];
    }

    /**
     * @before login
     * @before clearTestFolders
     */
    public function uploadThatCannotBeProcessedTakesUpStorageSpace(FunctionalTester $I): void
    {
        $I->wantTo('Count an uploaded file that cannot be processed towards the used storage space.');

        $storageUsed = $this->getTestStation()->media_storage_location->storageUsedBytes;

        $this->upload($I, 'Uploads', contents: self::NOT_MEDIA_CONTENTS);
        $I->seeResponseContainsJson(['success' => false, 'type' => 'CannotProcessMediaException']);

        $I->assertTrue($this->getMediaFilesystem()->fileExists('Uploads/test.mp3'));
        $I->assertSame(
            (string)$storageUsed->plus(strlen(self::NOT_MEDIA_CONTENTS)),
            (string)$this->getTestStation()->media_storage_location->storageUsedBytes
        );
    }
}
