<?php

declare(strict_types=1);

namespace Unit;

use App\Flysystem\Adapter\DropboxAdapter;
use App\Flysystem\RemoteFilesystem;
use Codeception\Test\Unit;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use League\Flysystem\UnableToCheckFileExistence;
use League\Flysystem\UnableToListContents;
use Mockery;
use Spatie\Dropbox\Client;
use Spatie\Dropbox\Exceptions\BadRequest;

final class DropboxAdapterTest extends Unit
{
    public function testMissingFileDoesNotExist(): void
    {
        $client = Mockery::mock(Client::class);
        $client->allows('getMetadata')->andThrow(
            new BadRequest(
                new Response(409, [], '{"error_summary": "path/not_found/", "error": {".tag": "path"}}')
            )
        );

        $this->assertFalse(new DropboxAdapter($client)->fileExists('song.mp3'));
    }

    public function testFailedExistenceCheckIsFilesystemError(): void
    {
        $client = Mockery::mock(Client::class);
        $client->allows('getMetadata')->andThrow(self::connectionFailure());

        $this->expectException(UnableToCheckFileExistence::class);
        new DropboxAdapter($client)->fileExists('song.mp3');
    }

    public function testFailedListingIsFilesystemError(): void
    {
        $client = Mockery::mock(Client::class);
        $client->allows('listFolder')->andThrow(self::connectionFailure());

        $this->expectException(UnableToListContents::class);
        new RemoteFilesystem(new DropboxAdapter($client))->listContents('/', true)->toArray();
    }

    private static function connectionFailure(): ConnectException
    {
        return new ConnectException('Connection refused', new Request('POST', 'https://api.dropboxapi.com/2'));
    }
}
