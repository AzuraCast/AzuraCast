<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Entity\Repository\PodcastEpisodeRepository;
use App\Entity\Repository\PodcastRepository;
use App\Exception\NotFoundException;
use App\Http\ServerRequest;
use App\Utilities\Types;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Routing\RouteContext;

/**
 * Require that the podcast has a published episode for public access
 */
final class RequirePublishedPodcastEpisodeMiddleware extends AbstractMiddleware
{
    public function __construct(
        private readonly PodcastRepository $podcastRepository,
        private readonly PodcastEpisodeRepository $episodeRepository
    ) {
    }

    public function __invoke(ServerRequest $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $station = $request->getStation();

        $publishedPodcastIds = $this->podcastRepository->getPodcastIdsWithPublishedEpisodes($station);

        $podcast = $request->getPodcast();

        if (!$podcast->is_enabled || !in_array($podcast->id, $publishedPodcastIds, true)) {
            throw NotFoundException::podcast();
        }

        // If an episode_id is specified, verify that the episode is published.
        $routeArgs = RouteContext::fromRequest($request)->getRoute()?->getArguments();

        if (isset($routeArgs['episode_id'])) {
            $episodeId = Types::stringOrNull($routeArgs['episode_id'], true);

            if ($episodeId === null) {
                throw NotFoundException::podcast();
            }

            $episode = $this->episodeRepository->fetchEpisodeForPodcast(
                $podcast,
                $episodeId
            );

            if ($episode === null || !$episode->isPublished()) {
                throw NotFoundException::podcast();
            }
        }

        return $handler->handle($request);
    }
}
