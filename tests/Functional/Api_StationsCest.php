<?php

declare(strict_types=1);

namespace Functional;

use FunctionalTester;

class Api_StationsCest extends CestAbstract
{
    /**
     * @before setupComplete
     */
    public function checkApiStation(FunctionalTester $I): void
    {
        $I->wantTo('Check station API endpoints.');

        $testStation = $this->getTestStation();
        $stationId = $testStation->id;

        $I->sendGET('/api/stations');
        $I->seeResponseContainsJson([
            'name' => $testStation->name,
        ]);

        $I->sendGET('/api/station/' . $stationId);
        $I->seeResponseContainsJson([
            'name' => $testStation->name,
        ]);

        $expectedServiceStatus = [
            'stationHasStarted' => $testStation->has_started,
            'stationNeedsRestart' => $testStation->needs_restart,
        ];

        $I->sendGET('/api/station/' . $stationId . '/status');
        $I->seeResponseCodeIsSuccessful();
        $I->seeResponseMatchesJsonType([
            'backendRunning' => 'boolean',
            'frontendRunning' => 'boolean',
            'stationHasStarted' => 'boolean',
            'stationNeedsRestart' => 'boolean',
        ]);
        $I->seeResponseContainsJson($expectedServiceStatus);

        $I->sendGET('/api/station/' . $stationId . '/profile');
        $I->seeResponseCodeIsSuccessful();
        $I->seeResponseMatchesJsonType([
            'stationHasStarted' => 'boolean',
            'stationNeedsRestart' => 'boolean',
        ], '$.services');
        $I->seeResponseContainsJson([
            'services' => $expectedServiceStatus,
        ]);
    }
}
