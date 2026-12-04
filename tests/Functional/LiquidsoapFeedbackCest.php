<?php

declare(strict_types=1);

namespace Functional;

use App\Entity\Enums\PlaylistOrders;
use App\Entity\Enums\PlaylistSources;
use App\Entity\Repository\StationPlaylistMediaRepository;
use App\Entity\Song;
use App\Entity\SongHistory;
use App\Entity\StationMedia;
use App\Entity\StationPlaylist;
use App\Entity\StationPlaylistMedia;
use App\Entity\StationQueue;
use App\Radio\Backend\Liquidsoap\Command\FeedbackCommand;
use FunctionalTester;
use RuntimeException;

final class LiquidsoapFeedbackCest extends CestAbstract
{
    private const int CUED_AT = 1_788_000_000; // 2026-08-29 10:40:00 UTC

    /**
     * @before setupComplete
     */
    public function fallbackPlayConsumesPlaylistMedia(FunctionalTester $I): void
    {
        $I->wantTo('Mark playlist media as played when Liquidsoap reports a track without a queue row.');

        $playlist = $this->seedPlaylist();
        $played = $this->addMedia($playlist, 'played.mp3');
        $remaining = $this->addMedia($playlist, 'remaining.mp3');

        $this->sendFeedback($I, [
            'media_id' => (string) $played->id,
            'playlist_id' => (string) $playlist->id,
        ]);

        $spm = $this->findPlaylistMedia($playlist, $played);

        $I->assertFalse($spm->is_queued);
        $I->assertGreaterThan(0, $spm->last_played);
        $I->assertTrue($this->findPlaylistMedia($playlist, $remaining)->is_queued);
        $I->assertNull($this->em->refetch($playlist)->queue_reset_at);
    }

    /**
     * @before setupComplete
     */
    public function exhaustedPlaylistIsResetAfterFallbackPlay(FunctionalTester $I): void
    {
        $I->wantTo('Reset the playlist queue once Liquidsoap has played its last queued track.');

        $playlist = $this->seedPlaylist();
        $media = $this->addMedia($playlist, 'only.mp3');

        $this->sendFeedback($I, [
            'media_id' => (string) $media->id,
            'playlist_id' => (string) $playlist->id,
        ]);

        $I->assertTrue($this->findPlaylistMedia($playlist, $media)->is_queued);
        $I->assertNotNull($this->em->refetch($playlist)->queue_reset_at);
    }

    /**
     * @before setupComplete
     */
    public function queuedPlayLeavesPlaylistMediaToTheQueueBuilder(FunctionalTester $I): void
    {
        $I->wantTo('Leave playlist media untouched when Liquidsoap reports a track that has a queue row.');

        $playlist = $this->seedPlaylist();
        $media = $this->addMedia($playlist, 'cued.mp3');

        $spm = $this->findPlaylistMedia($playlist, $media);
        $spm->played(self::CUED_AT);
        $this->em->persist($spm);

        $row = StationQueue::fromMedia($this->getTestStation(), $media);
        $row->playlist = $playlist;
        $row->sent_to_autodj = true;

        $this->em->persist($row);
        $this->em->flush();

        $this->sendFeedback($I, [
            'media_id' => (string) $media->id,
            'playlist_id' => (string) $playlist->id,
            'sq_id' => (string) $row->id,
        ]);

        $spm = $this->findPlaylistMedia($playlist, $media);
        $I->assertFalse($spm->is_queued);
        $I->assertSame(self::CUED_AT, $spm->last_played);

        $row = $this->em->find(StationQueue::class, $row->id);
        $I->assertTrue($row instanceof StationQueue && $row->is_played);
    }

    /**
     * @before setupComplete
     */
    public function remoteFeedbackLinksQueueRowAndPlaylist(FunctionalTester $I): void
    {
        $I->wantTo('Link the history of a remote URL item to its queue row and playlist.');

        $playlist = $this->seedRemotePlaylist();
        $row = $this->addRemoteQueueRow($playlist);

        $this->sendFeedback($I, [
            'title' => $playlist->name,
            'playlist_id' => (string) $playlist->id,
            'sq_id' => (string) $row->id,
        ]);

        $currentSong = $this->getTestStation()->current_song;
        $I->assertInstanceOf(SongHistory::class, $currentSong);
        $I->assertSame($playlist->id, $currentSong->playlist?->id);
        $I->assertEqualsWithDelta(3600.0, (float) $currentSong->duration, 0.001);

        $row = $this->em->find(StationQueue::class, $row->id);
        $I->assertTrue($row instanceof StationQueue && $row->is_played);
    }

    /**
     * @before setupComplete
     */
    public function repeatedRemoteFeedbackKeepsOneHistoryRow(FunctionalTester $I): void
    {
        $I->wantTo('Ignore a repeated feedback call for the same remote URL item.');

        $playlist = $this->seedRemotePlaylist();
        $row = $this->addRemoteQueueRow($playlist);

        $payload = [
            'title' => $playlist->name,
            'playlist_id' => (string) $playlist->id,
            'sq_id' => (string) $row->id,
        ];

        $this->sendFeedback($I, $payload);

        $I->expectThrowable(
            RuntimeException::class,
            function () use ($payload): void {
                $this->di->get(FeedbackCommand::class)->run($this->getTestStation(), true, $payload);
            }
        );

        $I->assertSame(1, $this->countHistoryRows());
    }

    /**
     * @before setupComplete
     */
    public function nextRemoteItemWithTheSameTitleGetsItsOwnHistoryRow(FunctionalTester $I): void
    {
        $I->wantTo('Record two consecutive remote URL items of one playlist as two history rows.');

        $playlist = $this->seedRemotePlaylist();
        $firstRow = $this->addRemoteQueueRow($playlist);
        $secondRow = $this->addRemoteQueueRow($playlist);

        foreach ([$firstRow, $secondRow] as $row) {
            $this->sendFeedback($I, [
                'title' => $playlist->name,
                'playlist_id' => (string) $playlist->id,
                'sq_id' => (string) $row->id,
            ]);
        }

        $I->assertSame(2, $this->countHistoryRows());
    }

    /**
     * @before setupComplete
     */
    public function feedbackWithoutQueueRowKeepsThePlaylist(FunctionalTester $I): void
    {
        $I->wantTo('Attach the playlist to the history of a remote URL item that has no queue row.');

        $playlist = $this->seedRemotePlaylist();

        $this->sendFeedback($I, [
            'title' => $playlist->name,
            'playlist_id' => (string) $playlist->id,
        ]);

        $currentSong = $this->getTestStation()->current_song;
        $I->assertInstanceOf(SongHistory::class, $currentSong);
        $I->assertSame($playlist->id, $currentSong->playlist?->id);
    }

    private function seedPlaylist(): StationPlaylist
    {
        $playlist = new StationPlaylist($this->getTestStation());
        $playlist->name = 'Sequential';
        $playlist->source = PlaylistSources::Songs;
        $playlist->order = PlaylistOrders::Sequential;

        $this->em->persist($playlist);
        $this->em->flush();

        return $playlist;
    }

    private function seedRemotePlaylist(): StationPlaylist
    {
        $playlist = new StationPlaylist($this->getTestStation());
        $playlist->name = 'Remote Show';
        $playlist->source = PlaylistSources::RemoteUrl;
        $playlist->remote_url = 'https://remote-url.example.com/stream.mp3';

        $this->em->persist($playlist);
        $this->em->flush();

        return $playlist;
    }

    private function addRemoteQueueRow(StationPlaylist $playlist): StationQueue
    {
        $row = new StationQueue($this->getTestStation(), Song::createFromText($playlist->name));
        $row->playlist = $this->em->refetch($playlist);
        $row->autodj_custom_uri = $playlist->remote_url;
        $row->duration = 3600;
        $row->sent_to_autodj = true;

        $this->em->persist($row);
        $this->em->flush();

        return $row;
    }

    private function countHistoryRows(): int
    {
        return $this->em->getRepository(SongHistory::class)->count([
            'station' => $this->getTestStation(),
        ]);
    }

    private function addMedia(StationPlaylist $playlist, string $path): StationMedia
    {
        $media = $this->uploadTestSong($path);

        $this->di->get(StationPlaylistMediaRepository::class)->addMediaToPlaylist($media, $playlist);
        $this->em->flush();

        return $media;
    }

    /**
     * @param array<string, string> $payload
     */
    private function sendFeedback(FunctionalTester $I, array $payload): void
    {
        $handled = $this->di->get(FeedbackCommand::class)->run($this->getTestStation(), true, $payload);
        $this->em->clear();

        $I->assertTrue($handled, 'Feedback should be processed.');
    }

    private function findPlaylistMedia(StationPlaylist $playlist, StationMedia $media): StationPlaylistMedia
    {
        $spm = $this->di->get(StationPlaylistMediaRepository::class)->findByPlaylistAndMedia($playlist, $media);

        if ($spm === null) {
            throw new RuntimeException('No playlist media found.');
        }

        return $spm;
    }
}
