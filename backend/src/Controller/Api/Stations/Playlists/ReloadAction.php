<?php

declare(strict_types=1);

namespace App\Controller\Api\Stations\Playlists;

use App\Controller\SingleActionInterface;
use App\Entity\Api\Error;
use App\Entity\Api\Status;
use App\Entity\Enums\PlaylistRemoteTypes;
use App\Entity\Enums\PlaylistSources;
use App\Entity\Repository\StationPlaylistRepository;
use App\Exception\RemoteUrlUnavailableException;
use App\Http\Response;
use App\Http\ServerRequest;
use App\OpenApi;
use App\Radio\AutoDJ\RemoteUrl\RemotePlaylistEntryProvider;
use OpenApi\Attributes as OA;
use Psr\Http\Message\ResponseInterface;

#[OA\Put(
    path: '/station/{station_id}/playlist/{id}/reload',
    operationId: 'putReloadPlaylist',
    summary: 'Load a remote playlist (M3U/PLS) again and start it over at its first entry.',
    tags: [OpenApi::TAG_STATIONS_PLAYLISTS],
    parameters: [
        new OA\Parameter(ref: OpenApi::REF_STATION_ID_REQUIRED),
        new OA\Parameter(
            name: 'id',
            description: 'Playlist ID',
            in: 'path',
            required: true,
            schema: new OA\Schema(type: 'integer', format: 'int64')
        ),
    ],
    responses: [
        new OpenApi\Response\Success(),
        new OpenApi\Response\AccessDenied(),
        new OpenApi\Response\NotFound(),
        new OpenApi\Response\GenericError(),
    ]
)]
final readonly class ReloadAction implements SingleActionInterface
{
    public function __construct(
        private StationPlaylistRepository $playlistRepo,
        private RemotePlaylistEntryProvider $remotePlaylistEntryProvider,
    ) {
    }

    public function __invoke(
        ServerRequest $request,
        Response $response,
        array $params
    ): ResponseInterface {
        /** @var string $id */
        $id = $params['id'];

        $record = $this->playlistRepo->requireForStation($id, $request->getStation());

        if (
            $record->source !== PlaylistSources::RemoteUrl
            || $record->remote_type !== PlaylistRemoteTypes::Playlist
        ) {
            return $response->withStatus(400)
                ->withJson(new Error(400, 'Only remote URL playlists of the type "Playlist" can be reloaded.'));
        }

        try {
            $entries = $this->remotePlaylistEntryProvider->reload($record);
        } catch (RemoteUrlUnavailableException $exception) {
            return $response->withStatus(500)
                ->withJson(new Error(500, $exception->getMessage()));
        }

        $entryCount = count($entries);

        return $response->withJson(
            new Status(
                true,
                n__(
                    'Remote playlist reloaded with %d entry.',
                    'Remote playlist reloaded with %d entries.',
                    $entryCount,
                    $entryCount
                )
            )
        );
    }
}
