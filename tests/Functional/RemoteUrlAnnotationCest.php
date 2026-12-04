<?php

declare(strict_types=1);

namespace Functional;

use App\Entity\Enums\PlaylistOrders;
use App\Entity\Enums\PlaylistRemoteTypes;
use App\Entity\Enums\PlaylistSources;
use App\Entity\Repository\StationPlaylistMediaRepository;
use App\Entity\Song;
use App\Entity\StationPlaylist;
use App\Entity\StationQueue;
use App\Radio\AutoDJ\Annotations;
use App\Radio\AutoDJ\RemoteUrl\RemotePlaylistPause;
use App\Radio\Backend\Liquidsoap\Command\NextSongCommand;
use App\Radio\Backend\Liquidsoap\ConfigWriter;
use App\Radio\Backend\Liquidsoap\RemoteProtocolUriBuilder;
use App\Tests\AutoDJ\FakeRemoteStreamProbe;
use App\Tests\AutoDJ\FakeRemoteUrlResolver;
use App\Utilities\Time;
use App\Utilities\Types;
use DI\Container;
use FunctionalTester;
use LogicException;
use Symfony\Component\EventDispatcher\EventDispatcher;

final class RemoteUrlAnnotationCest extends CestAbstract
{
    private const string REMOTE_URL = "https://remote-url.example.com/it's-live.mp3";

    /**
     * @before setupComplete
     */
    public function remoteRowIsSentThroughTheRemoteProtocol(FunctionalTester $I): void
    {
        $I->wantTo('Send a remote URL queue row to Liquidsoap through the remote protocol with its cue-out.');

        $playlist = $this->seedRemotePlaylist(self::REMOTE_URL);
        $row = $this->addRemoteRow($playlist);

        $this->em->clear();

        $nextSong = $this->makeNextSongCommand([])->run($this->getTestStation(), true);
        $nextSong = Types::array($nextSong);
        $uri = Types::string($nextSong['uri'] ?? null);

        $I->assertTrue($nextSong['is_remote'] ?? null);
        $I->assertStringEndsWith(':remote:https://remote-url.example.com/it%27s-live.mp3', $uri);

        $playSeconds = ConfigWriter::annotateValue(1800.0);
        $annotations = $this->parseAnnotations($I, $uri);

        $I->assertSame('Remote Show', $annotations['title'] ?? null);
        $I->assertSame((string) $row->id, $annotations['sq_id'] ?? null);
        $I->assertSame((string) $playlist->id, $annotations['playlist_id'] ?? null);
        $I->assertSame($playSeconds, $annotations['liq_cue_out'] ?? null);
        $I->assertSame($playSeconds, $annotations['duration'] ?? null);
        $I->assertSame('true', $annotations['liq_disable_autocue'] ?? null);

        $this->em->clear();

        $row = $this->em->find(StationQueue::class, $row->id);
        $I->assertTrue($row instanceof StationQueue && $row->sent_to_autodj);
    }

    /**
     * @before setupComplete
     */
    public function unplayableRemoteRowIsReplacedByTheNextTrack(FunctionalTester $I): void
    {
        $I->wantTo('Drop a remote URL row that fails the probe, pause its playlist and send the next track instead.');

        $this->seedSongsPlaylist();
        $playlist = $this->seedRemotePlaylist(self::REMOTE_URL);
        $row = $this->addRemoteRow($playlist);

        $this->em->clear();

        $nextSong = $this->makeNextSongCommand([self::REMOTE_URL])->run($this->getTestStation(), true);
        $nextSong = Types::array($nextSong);

        $I->assertFalse($nextSong['is_remote'] ?? null);
        $I->assertStringContainsString(':media:', Types::string($nextSong['uri'] ?? null));

        $this->em->clear();

        $I->assertNull($this->em->find(StationQueue::class, $row->id));

        $playlist = $this->em->find(StationPlaylist::class, $playlist->id);
        $I->assertTrue(
            $playlist instanceof StationPlaylist && $this->di->get(RemotePlaylistPause::class)->isActive($playlist)
        );
    }

    private function seedRemotePlaylist(string $remoteUrl): StationPlaylist
    {
        $playlist = new StationPlaylist($this->getTestStation());
        $playlist->name = 'Remote Show';
        $playlist->source = PlaylistSources::RemoteUrl;
        $playlist->remote_type = PlaylistRemoteTypes::Stream;
        $playlist->remote_url = $remoteUrl;

        $this->em->persist($playlist);
        $this->em->flush();

        return $playlist;
    }

    private function seedSongsPlaylist(): void
    {
        $playlist = new StationPlaylist($this->getTestStation());
        $playlist->name = 'General';
        $playlist->source = PlaylistSources::Songs;
        $playlist->order = PlaylistOrders::Sequential;

        $this->em->persist($playlist);
        $this->em->flush();

        $media = $this->uploadTestSong('general.mp3');
        $this->di->get(StationPlaylistMediaRepository::class)->addMediaToPlaylist($media, $playlist);
        $this->em->flush();
    }

    private function addRemoteRow(StationPlaylist $playlist): StationQueue
    {
        $now = Time::nowUtc();

        $row = new StationQueue($this->getTestStation(), Song::createFromText($playlist->name));
        $row->playlist = $this->em->refetch($playlist);
        $row->autodj_custom_uri = $playlist->remote_url;
        $row->duration = 1800;
        $row->timestamp_cued = $now;
        $row->timestamp_played = $now;

        $this->em->persist($row);
        $this->em->flush();

        return $row;
    }

    /**
     * @param list<string> $unplayableUrls
     */
    private function makeNextSongCommand(array $unplayableUrls): NextSongCommand
    {
        $container = $this->di;
        if (!$container instanceof Container) {
            throw new LogicException('The remote URL annotation cest needs the PHP-DI container.');
        }

        $eventDispatcher = new EventDispatcher();

        $annotations = $container->make(Annotations::class, [
            'eventDispatcher' => $eventDispatcher,
            'remoteProtocolUriBuilder' => new RemoteProtocolUriBuilder(
                FakeRemoteUrlResolver::create([]),
                FakeRemoteStreamProbe::create($unplayableUrls)
            ),
        ]);
        $eventDispatcher->addSubscriber($annotations);

        return $container->make(NextSongCommand::class, [
            'annotations' => $annotations,
        ]);
    }

    /**
     * @return array<string, string>
     */
    private function parseAnnotations(FunctionalTester $I, string $annotated): array
    {
        $I->assertStringStartsWith('annotate:', $annotated);

        preg_match_all('/(\w+)="((?:[^"\\\\]|\\\\.)*)"/', $annotated, $matches);

        return array_combine($matches[1], $matches[2]);
    }
}
