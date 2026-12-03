<?php

declare(strict_types=1);

namespace Functional;

use App\Entity\Station;
use App\Entity\StationRemote;
use App\Event\Radio\GenerateRawNowPlaying;
use App\Radio\Adapters;
use App\Radio\Enums\RemoteAdapters;
use App\Radio\Remote\RemoteRelayAdapterFactory;
use App\Service\GuzzleFactory;
use App\Sync\NowPlaying\Task\NowPlayingTask;
use App\Utilities\UserUrlFilter;
use FunctionalTester;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use LogicException;
use NowPlaying\Enums\AdapterTypes;
use NowPlaying\Result\Result;
use Psr\Log\NullLogger;

final class RemoteRelayNowPlayingCest extends CestAbstract
{
    private const string RELAY_URL = 'http://relay.example.com:8000';

    private const string ICECAST_STATUS = <<<'JSON'
        {
            "icestats": {
                "source": {
                    "listenurl": "http://relay.example.com:8000/radio.mp3",
                    "listeners": 7,
                    "server_type": "audio/mpeg",
                    "title": "Relay Song"
                }
            }
        }
        JSON;

    public function redirectsToInternalAddressesAreNotFollowed(FunctionalTester $I): void
    {
        $I->wantTo('Stop a remote relay status request that redirects to an internal address.');

        $mockHandler = new MockHandler([
            new Response(302, ['Location' => 'http://127.0.0.1:8000/status-json.xsl']),
            new Response(200, [], self::ICECAST_STATUS),
        ]);

        $I->expectThrowable(
            LogicException::class,
            fn() => $this->getRelayNowPlayingAsync($mockHandler)->wait()
        );
        $I->assertSame(1, $mockHandler->count());
    }

    public function redirectsToPublicAddressesAreFollowed(FunctionalTester $I): void
    {
        $I->wantTo('Follow a remote relay status redirect to a public address.');

        $mockHandler = new MockHandler([
            new Response(302, ['Location' => 'http://8.8.8.8:8000/status-json.xsl']),
            new Response(200, [], self::ICECAST_STATUS),
        ]);

        $result = $this->getRelayNowPlayingAsync($mockHandler)->wait();

        $I->assertSame(0, $mockHandler->count());
        $I->assertSame(7, $result->listeners->total);
    }

    public function failingRelayKeepsStationNowPlaying(FunctionalTester $I): void
    {
        $I->wantTo('Keep the station NowPlaying result when one of its remote relays fails.');

        $station = new Station();

        $remote = new StationRemote($station);
        $remote->type = RemoteAdapters::Icecast;
        $remote->display_name = 'Internal Relay';
        $remote->url = 'http://127.0.0.1:8000';
        $station->remotes->add($remote);

        $stationResult = Result::blank();

        $event = new GenerateRawNowPlaying($this->di->get(Adapters::class), $station);
        $event->setResult($stationResult);

        $this->di->get(NowPlayingTask::class)->addToRawFromRemotes($event);

        $I->assertSame($stationResult, $event->getResult());
    }

    private function getRelayNowPlayingAsync(MockHandler $mockHandler): PromiseInterface
    {
        $adapterFactory = new RemoteRelayAdapterFactory(
            new GuzzleFactory(['handler' => HandlerStack::create($mockHandler)]),
            $this->di->get(UserUrlFilter::class),
            new NullLogger()
        );

        return $adapterFactory->getAdapter(AdapterTypes::Icecast, self::RELAY_URL)->getNowPlayingAsync();
    }
}
