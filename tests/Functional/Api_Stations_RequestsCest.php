<?php

declare(strict_types=1);

namespace Functional;

use App\Service\PlaylistConfiguration\ImportSummary;
use App\Service\PlaylistConfiguration\PlaylistConfigurationImporter;
use App\Tests\AutoDJ\DumpLoader;
use Carbon\CarbonImmutable;
use FunctionalTester;
use Psr\Cache\CacheItemPoolInterface;

final class Api_Stations_RequestsCest extends CestAbstract
{
    /**
     * @before login
     */
    public function listRequestableTracksOnAir(FunctionalTester $I): void
    {
        $I->wantTo('List only the tracks of playlists that offer requests now via API.');

        $this->importShows();

        $listUrl = '/api/station/' . $this->getTestStation()->id . '/requests';

        try {
            // Morning Show: Holiday Music and Morning Music
            $this->freezeTime('2026-12-07T07:00:00+00:00');

            $I->sendGet($listUrl);
            $I->seeResponseCodeIs(200);
            $I->assertSame(
                ['Song 1', 'Song 2', 'Song 3', 'Song 4'],
                $I->grabDataFromResponseByJsonPath('$[*].song.title')
            );

            // Day Show: Holiday Music sits in a slot with allowed_requests none
            $this->freezeTime('2026-12-07T10:00:00+00:00');

            $I->sendGet($listUrl);
            $I->seeResponseCodeIs(200);
            $I->assertSame(
                ['Song 5', 'Song 6'],
                $I->grabDataFromResponseByJsonPath('$[*].song.title')
            );

            // No show scheduled
            $this->freezeTime('2026-12-07T11:30:00+00:00');

            $I->sendGet($listUrl);
            $I->seeResponseCodeIs(500);
            $I->seeResponseContainsJson(['message' => 'This station does not currently accept requests.']);
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    /**
     * @before login
     */
    public function submitRequestsOnlyForTracksOnAir(FunctionalTester $I): void
    {
        $I->wantTo('Only accept requests for tracks of playlists that offer requests now via API.');

        $summary = $this->importShows();

        $requestUrl = '/api/station/' . $this->getTestStation()->id . '/request/';

        try {
            // Day Show
            $this->freezeTime('2026-12-07T10:00:00+00:00');

            // Late Music only plays through the Late Show
            $I->sendPost($requestUrl . $summary->mediaByRef['m7']->unique_id);
            $I->seeResponseCodeIs(500);
            $I->seeResponseContainsJson([
                'message' => 'Cannot submit request: This track can\'t be requested right now.',
            ]);

            $I->sendPost($requestUrl . $summary->mediaByRef['m5']->unique_id);
            $I->seeResponseCodeIs(200);
            $I->seeResponseContainsJson(['success' => true]);
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    /**
     * Import the show groups of the request list fixture into the test station with requests turned on.
     *
     * The station's own empty default playlist is removed first, since it would always offer requests.
     */
    private function importShows(): ImportSummary
    {
        $station = $this->getTestStation();
        $station->enable_requests = true;
        $station->timezone = 'UTC';

        foreach ($station->playlists as $playlist) {
            $this->em->remove($playlist);
        }

        $this->em->persist($station);

        $summary = $this->di->get(PlaylistConfigurationImporter::class)->import(
            DumpLoader::loadDump('requests/request-list-group-members'),
            $station
        );

        $this->em->flush();

        return $summary;
    }

    /**
     * Freeze the clock and drop cached request lists, which expire by the real clock.
     */
    private function freezeTime(string $now): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse($now));

        $this->di->get(CacheItemPoolInterface::class)->clear();
    }
}
