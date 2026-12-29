<?php

declare(strict_types=1);

namespace Functional;

use FunctionalTester;

class Frontend_IndexCest extends CestAbstract
{
    /**
     * @before login
     */
    public function seeHomepage(FunctionalTester $I): void
    {
        $I->wantTo('See the proper data on the homepage.');

        $I->amOnPage('/dashboard');
        $I->seeInTitle('Dashboard');
    }
}
