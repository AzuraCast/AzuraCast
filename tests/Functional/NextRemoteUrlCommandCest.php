<?php

declare(strict_types=1);

namespace Functional;

use App\Entity\Enums\PlaylistRemoteTypes;
use App\Entity\Enums\PlaylistSources;
use App\Entity\Enums\PlaylistTypes;
use App\Entity\StationPlaylist;
use App\Entity\StationSchedule;
use App\Radio\AutoDJ\RemoteUrl\RemotePlaylistEntryProvider;
use App\Radio\AutoDJ\RemoteUrl\RemotePlaylistPause;
use App\Radio\AutoDJ\RemoteUrl\RemoteStreamProbe;
use App\Radio\AutoDJ\RemoteUrl\RemoteUrlResolver;
use App\Radio\Backend\Liquidsoap\Command\NextRemoteUrlCommand;
use App\Radio\Backend\Liquidsoap\ConfigWriter;
use App\Radio\Backend\Liquidsoap\RemoteProtocolUriBuilder;
use App\Tests\AutoDJ\FakeRemoteStreamProbe;
use App\Tests\AutoDJ\FakeRemoteUrlResolver;
use App\Utilities\Types;
use DI\Container;
use FunctionalTester;
use InvalidArgumentException;
use LogicException;
use Mockery;

final class NextRemoteUrlCommandCest extends CestAbstract
{
    private const string STREAM_URL = 'https://remote-url.example.com/stream.mp3';

    private const string PLAYLIST_URL = 'https://remote-url.example.com/list.m3u';

    /**
     * @before setupComplete
     */
    public function onlyTheAutoDjGetsRemoteUrls(FunctionalTester $I): void
    {
        $I->wantTo('Return no URL for requests that do not come from the AutoDJ.');

        $this->useManualAutoDj();
        $playlist = $this->seedRemotePlaylist();

        $I->assertSame(
            ['uri' => null],
            $this->makeCommand()->run(
                station: $this->getTestStation(),
                asAutoDj: false,
                payload: ['playlist_id' => $playlist->id]
            )
        );
    }

    /**
     * @before setupComplete
     */
    public function onlyAdvancedPlaylistsGetUrlsWithoutManualAutoDjMode(FunctionalTester $I): void
    {
        $I->wantTo('Only return URLs for Advanced remote URL playlists when Manual AutoDJ mode is off.');

        $standard = $this->seedRemotePlaylist();
        $advanced = $this->seedRemotePlaylist(type: PlaylistTypes::Advanced);

        $I->expectThrowable(
            LogicException::class,
            fn() => $this->runCommand($standard)
        );

        $I->assertStringEndsWith(':remote:' . self::STREAM_URL, Types::string($this->runCommand($advanced)));
    }

    /**
     * @before setupComplete
     */
    public function unknownOrDisabledPlaylistsAreRefused(FunctionalTester $I): void
    {
        $I->wantTo('Refuse unknown and disabled remote URL playlists.');

        $this->useManualAutoDj();

        $disabled = $this->seedRemotePlaylist();
        $disabled->is_enabled = false;
        $this->em->persist($disabled);
        $this->em->flush();

        $I->expectThrowable(
            InvalidArgumentException::class,
            fn() => $this->makeCommand()->run($this->getTestStation(), true, ['playlist_id' => 999999999])
        );

        $I->expectThrowable(
            InvalidArgumentException::class,
            fn() => $this->runCommand($disabled)
        );
    }

    /**
     * @before setupComplete
     */
    public function cueOutFollowsThePlayLengthRules(FunctionalTester $I): void
    {
        $I->wantTo('Leave the cue-out out only for General Rotation with a schedule block.');

        $this->useManualAutoDj();

        $rotation = $this->seedRemotePlaylist(playMinutes: 15);
        $block = $this->seedRemotePlaylist(schedules: [[2200, 2300]]);
        $playOnce = $this->seedRemotePlaylist(playMinutes: 10, schedules: [[800, 800]]);
        $hourly = $this->seedRemotePlaylist(type: PlaylistTypes::OncePerHour, playMinutes: 5, schedules: [[600, 1800]]);

        $I->assertSame(ConfigWriter::annotateValue(900.0), $this->getCueOut($I, $rotation));
        $I->assertNull($this->getCueOut($I, $block));
        $I->assertSame(ConfigWriter::annotateValue(600.0), $this->getCueOut($I, $playOnce));
        $I->assertSame(ConfigWriter::annotateValue(300.0), $this->getCueOut($I, $hourly));
    }

    /**
     * @before setupComplete
     */
    public function remotePlaylistEntriesAreServedInOrder(FunctionalTester $I): void
    {
        $I->wantTo('Serve the entries of a remote M3U playlist one by one in file order.');

        $this->useManualAutoDj();
        $playlist = $this->seedRemotePlaylist(
            remoteType: PlaylistRemoteTypes::Playlist,
            remoteUrl: self::PLAYLIST_URL
        );

        $command = $this->makeCommand(remoteBodies: [
            self::PLAYLIST_URL => "#EXTM3U\nhttps://remote-url.example.com/one.mp3\ntwo.mp3\n",
        ]);

        $I->assertStringEndsWith(
            ':remote:https://remote-url.example.com/one.mp3',
            Types::string($this->runCommand($playlist, $command))
        );
        $I->assertStringEndsWith(
            ':remote:https://remote-url.example.com/two.mp3',
            Types::string($this->runCommand($playlist, $command))
        );
    }

    /**
     * @before setupComplete
     */
    public function unplayableRemoteUrlPausesThePlaylist(FunctionalTester $I): void
    {
        $I->wantTo('Return no URL and pause the playlist when its remote URL fails the probe.');

        $this->useManualAutoDj();
        $playlist = $this->seedRemotePlaylist();

        $I->assertNull($this->runCommand($playlist, $this->makeCommand(unplayableUrls: [self::STREAM_URL])));
        $I->assertTrue($this->di->get(RemotePlaylistPause::class)->isActive($playlist));
    }

    /**
     * @before setupComplete
     */
    public function pausedPlaylistIsNotFetched(FunctionalTester $I): void
    {
        $I->wantTo('Return no URL for a paused remote URL playlist without contacting the remote server.');

        $this->useManualAutoDj();
        $playlist = $this->seedRemotePlaylist();

        $this->di->get(RemotePlaylistPause::class)->pauseAfterFailure($playlist, 'Paused by the test.');

        $networkCalls = [];
        $recordNetworkCall = static function (string $url) use (&$networkCalls): string {
            $networkCalls[] = $url;
            return $url;
        };

        $resolver = Mockery::mock(RemoteUrlResolver::class);
        $resolver->allows('resolveFinalUrl')->andReturnUsing($recordNetworkCall);
        $resolver->allows('fetchPlaylistBody')->andReturnUsing($recordNetworkCall);

        $probe = Mockery::mock(RemoteStreamProbe::class);
        $probe->allows('assertPlayable')->andReturnUsing(
            static function (string $url) use ($recordNetworkCall): void {
                $recordNetworkCall($url);
            }
        );

        $I->assertNull($this->runCommand($playlist, $this->buildCommand($resolver, $probe)));
        $I->assertSame([], $networkCalls, 'A paused playlist must not contact the remote server.');
    }

    private function useManualAutoDj(): void
    {
        $station = $this->getTestStation();

        $backendConfig = $station->backend_config;
        $backendConfig->use_manual_autodj = true;
        $station->backend_config = $backendConfig;

        $this->em->persist($station);
        $this->em->flush();
    }

    /**
     * @param list<array{int, int}> $schedules Start and end time codes
     */
    private function seedRemotePlaylist(
        PlaylistTypes $type = PlaylistTypes::Standard,
        PlaylistRemoteTypes $remoteType = PlaylistRemoteTypes::Stream,
        string $remoteUrl = self::STREAM_URL,
        int $playMinutes = StationPlaylist::DEFAULT_REMOTE_PLAY_MINUTES,
        array $schedules = []
    ): StationPlaylist {
        $playlist = new StationPlaylist($this->getTestStation());
        $playlist->name = 'Remote Show';
        $playlist->source = PlaylistSources::RemoteUrl;
        $playlist->type = $type;
        $playlist->remote_type = $remoteType;
        $playlist->remote_url = $remoteUrl;
        $playlist->remote_play_minutes = $playMinutes;
        $this->em->persist($playlist);

        foreach ($schedules as [$startTime, $endTime]) {
            $schedule = new StationSchedule($playlist);
            $schedule->start_time = $startTime;
            $schedule->end_time = $endTime;
            $this->em->persist($schedule);
            $playlist->schedule_items->add($schedule);
        }

        $this->em->flush();

        return $playlist;
    }

    private function getCueOut(FunctionalTester $I, StationPlaylist $playlist): ?string
    {
        $uri = Types::string($this->runCommand($playlist));

        $I->assertStringStartsWith('annotate:', $uri);

        preg_match_all('/(\w+)="((?:[^"\\\\]|\\\\.)*)"/', $uri, $matches);
        $annotations = array_combine($matches[1], $matches[2]);

        $I->assertSame('true', $annotations['liq_disable_autocue'] ?? null);

        return $annotations['liq_cue_out'] ?? null;
    }

    private function runCommand(StationPlaylist $playlist, ?NextRemoteUrlCommand $command = null): ?string
    {
        $result = ($command ?? $this->makeCommand())->run(
            $this->getTestStation(),
            true,
            ['playlist_id' => $playlist->id]
        );

        return Types::stringOrNull(Types::array($result)['uri'] ?? null);
    }

    /**
     * @param array<string, string> $remoteBodies
     * @param list<string> $unplayableUrls
     */
    private function makeCommand(array $remoteBodies = [], array $unplayableUrls = []): NextRemoteUrlCommand
    {
        return $this->buildCommand(
            FakeRemoteUrlResolver::create($remoteBodies),
            FakeRemoteStreamProbe::create($unplayableUrls)
        );
    }

    private function buildCommand(RemoteUrlResolver $resolver, RemoteStreamProbe $probe): NextRemoteUrlCommand
    {
        $container = $this->di;
        if (!$container instanceof Container) {
            throw new LogicException('The remote URL command cest needs the PHP-DI container.');
        }

        return $container->make(NextRemoteUrlCommand::class, [
            'remotePlaylistEntryProvider' => $container->make(RemotePlaylistEntryProvider::class, [
                'remoteUrlResolver' => $resolver,
            ]),
            'remoteProtocolUriBuilder' => new RemoteProtocolUriBuilder($resolver, $probe),
        ]);
    }
}
