<?php

declare(strict_types=1);

namespace App\Controller\Api\Stations\Requests;

use App\Controller\Api\Stations\AbstractSearchableListAction;
use App\Entity\Api\StationRequest;
use App\Entity\ApiGenerator\SongApiGenerator;
use App\Entity\Repository\StationRequestRepository;
use App\Entity\StationMedia;
use App\Exception\StationUnsupportedException;
use App\Http\Response;
use App\Http\ServerRequest;
use App\OpenApi;
use OpenApi\Attributes as OA;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Http\Message\ResponseInterface;

#[
    OA\Get(
        path: '/station/{station_id}/requests',
        operationId: 'getRequestableSongs',
        summary: 'Return a list of requestable songs.',
        security: [],
        tags: [OpenApi::TAG_PUBLIC_STATIONS],
        parameters: [
            new OA\Parameter(ref: OpenApi::REF_STATION_ID_REQUIRED),
        ],
        responses: [
            new OpenApi\Response\Success(
                content: new OA\JsonContent(
                    type: 'array',
                    items: new OA\Items(ref: StationRequest::class)
                )
            ),
            new OpenApi\Response\AccessDenied(),
            new OpenApi\Response\NotFound(),
            new OpenApi\Response\GenericError(),
        ]
    )
]
final class ListAction extends AbstractSearchableListAction
{
    public function __construct(
        private readonly StationRequestRepository $requestRepo,
        SongApiGenerator $songApiGenerator,
        CacheItemPoolInterface $psr6Cache,
    ) {
        parent::__construct($songApiGenerator, $psr6Cache);
    }

    public function __invoke(
        ServerRequest $request,
        Response $response,
        array $params
    ): ResponseInterface {
        $station = $request->getStation();

        $playlists = $this->requestRepo->getRequestablePlaylistIds($station);
        if (empty($playlists)) {
            throw StationUnsupportedException::requests();
        }

        $paginator = $this->getPaginator($request, $playlists);

        $router = $request->getRouter();

        $paginator->setPostprocessor(
            function (StationMedia $media) use ($station, $router) {
                $row = new StationRequest();
                $row->song = ($this->songApiGenerator)($media, $station, $router->getBaseUrl());
                $row->request_id = $media->unique_id;
                $row->request_url = $router->named(
                    'api:requests:submit',
                    [
                        'station_id' => $station->id,
                        'media_id' => $media->unique_id,
                    ]
                );

                return $row;
            }
        );

        return $paginator->write($response);
    }
}
