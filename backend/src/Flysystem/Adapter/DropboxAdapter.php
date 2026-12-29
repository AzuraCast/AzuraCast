<?php

declare(strict_types=1);

namespace App\Flysystem\Adapter;

use League\Flysystem\StorageAttributes;
use League\Flysystem\UnableToCheckFileExistence;
use League\Flysystem\UnableToRetrieveMetadata;
use Spatie\Dropbox\Exceptions\BadRequest;
use Spatie\FlysystemDropbox\DropboxAdapter as SpatieDropboxAdapter;
use Throwable;

final class DropboxAdapter extends SpatieDropboxAdapter implements ExtendedAdapterInterface
{
    public function fileExists(string $path): bool
    {
        // Unlike other adapters, Spatie's doesn't wrap API errors as filesystem errors
        try {
            return parent::fileExists($path);
        } catch (Throwable $e) {
            throw UnableToCheckFileExistence::forLocation($path, $e);
        }
    }

    /** @inheritDoc */
    public function getMetadata(string $path): StorageAttributes
    {
        $location = $this->applyPathPrefix($path);

        try {
            $response = $this->client->getMetadata($location);
        } catch (BadRequest $e) {
            throw UnableToRetrieveMetadata::create($location, 'metadata', $e->getMessage());
        }

        return $this->normalizeResponse($response);
    }
}
