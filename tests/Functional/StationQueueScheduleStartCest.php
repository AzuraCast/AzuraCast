<?php

declare(strict_types=1);

namespace Functional;

use App\Entity\Enums\PlaylistOrders;
use App\Entity\Enums\PlaylistSources;
use App\Entity\Enums\PlaylistTypes;
use App\Entity\Repository\StationPlaylistMediaRepository;
use App\Entity\Repository\StationQueueRepository;
use App\Entity\StationMedia;
use App\Entity\StationPlaylist;
use App\Entity\StationPlaylistGroup;
use App\Entity\StationQueue;
use App\Entity\StationSchedule;
use App\Radio\AutoDJ\Annotations;
use App\Radio\AutoDJ\Queue;
use App\Radio\Backend\Liquidsoap\AutoCueCacheKey;
use App\Radio\Backend\Liquidsoap\Command\FeedbackCommand;
use App\Radio\Backend\Liquidsoap\Command\SaveCacheCommand;
use App\Radio\Enums\CrossfadeModes;
use Carbon\CarbonImmutable;
use FunctionalTester;
use LogicException;

final class StationQueueScheduleStartCest extends CestAbstract
{
    private const string DAY = '2026-10-19';

    private const string SENT_TRACK_EXPECTED_AT = '21:56:00';

    public function _after(FunctionalTester $I): void
    {
        CarbonImmutable::setTestNow();

        parent::_after($I);
    }

    /**
     * @before setupComplete
     */
    public function trackSlidingJustBeforeScheduleStartKeepsItsPlace(FunctionalTester $I): void
    {
        $I->wantTo('Keep a queued track that now starts a few seconds before its playlist is scheduled.');

        $this->seedPlaylists(scheduleStart: 2200, scheduleEnd: 2300);
        $sentTrack = $this->buildQueueAfterSentTrack(nextTrackExpectedAt: '22:00:02');

        $I->assertSame(
            ['21:56:00 Sent Track', '22:00:02 Program 1', '22:10:02 Program 2'],
            $this->upcomingQueue()
        );

        $this->startSentTrack($sentTrack, offsetSeconds: -6);

        $I->assertSame(
            ['21:59:56 Program 1', '22:09:56 Program 2', '22:19:56 Program 3'],
            $this->upcomingQueue()
        );
    }

    /**
     * @before setupComplete
     */
    public function trackSlidingToToleranceLimitKeepsItsPlace(FunctionalTester $I): void
    {
        $I->wantTo('Keep a queued track that now starts exactly 15 seconds before its playlist is scheduled.');

        $this->seedPlaylists(scheduleStart: 2200, scheduleEnd: 2300);
        $sentTrack = $this->buildQueueAfterSentTrack(nextTrackExpectedAt: '22:00:02');

        $this->startSentTrack($sentTrack, offsetSeconds: -17);

        $I->assertSame(
            ['21:59:45 Program 1', '22:09:45 Program 2', '22:19:45 Program 3'],
            $this->upcomingQueue()
        );
    }

    /**
     * @before setupComplete
     */
    public function trackSlidingPastToleranceLimitIsReplaced(FunctionalTester $I): void
    {
        $I->wantTo('Replace a queued track that now starts 16 seconds before its playlist is scheduled.');

        $this->seedPlaylists(scheduleStart: 2200, scheduleEnd: 2300);
        $sentTrack = $this->buildQueueAfterSentTrack(nextTrackExpectedAt: '22:00:02');

        $this->startSentTrack($sentTrack, offsetSeconds: -18);

        $I->assertSame(
            ['21:59:44 Filler 1', '22:03:44 Program 1', '22:13:44 Program 2'],
            $this->upcomingQueue()
        );
    }

    /**
     * @before setupComplete
     */
    public function trackSlidingPastScheduleEndIsReplaced(FunctionalTester $I): void
    {
        $I->wantTo('Replace a queued track that now starts after its playlist schedule has ended.');

        $this->seedPlaylists(scheduleStart: 2100, scheduleEnd: 2200);
        $sentTrack = $this->buildQueueAfterSentTrack(nextTrackExpectedAt: '21:59:58');

        $this->startSentTrack($sentTrack, offsetSeconds: 6);

        $I->assertSame(
            ['22:00:04 Filler 1', '22:04:04 Filler 2', '22:08:04 Filler 3'],
            $this->upcomingQueue()
        );
    }

    /**
     * @before setupComplete
     */
    public function pickJustBeforeScheduleStartPlaysProgram(FunctionalTester $I): void
    {
        $I->wantTo('Pick the program for a track expected a few seconds before its playlist is scheduled.');

        $this->seedPlaylists(scheduleStart: 2200, scheduleEnd: 2300);
        $this->buildQueueAfterSentTrack(nextTrackExpectedAt: '21:59:56');

        $I->assertSame(
            ['21:56:00 Sent Track', '21:59:56 Program 1', '22:09:56 Program 2'],
            $this->upcomingQueue()
        );
    }

    /**
     * @before setupComplete
     */
    public function pickPastToleranceLimitPlaysFiller(FunctionalTester $I): void
    {
        $I->wantTo('Pick a filler for a track expected 16 seconds before the program is scheduled.');

        $this->seedPlaylists(scheduleStart: 2200, scheduleEnd: 2300);
        $this->buildQueueAfterSentTrack(nextTrackExpectedAt: '21:59:44');

        $I->assertSame(
            ['21:56:00 Sent Track', '21:59:44 Filler 1', '22:03:44 Program 1'],
            $this->upcomingQueue()
        );
    }

    /**
     * @before setupComplete
     */
    public function trackOfEndingScheduleIsReplacedWhenNextScheduleStarts(FunctionalTester $I): void
    {
        $I->wantTo('Replace a queued track of an ending schedule when it now starts just before the next schedule.');

        $this->seedBackToBackPrograms();
        $sentTrack = $this->buildQueueAfterSentTrack(nextTrackExpectedAt: '21:59:40');

        $I->assertSame(
            ['21:56:00 Sent Track', '21:59:40 Early Program 1', '22:09:40 Late Program 1'],
            $this->upcomingQueue()
        );

        $this->startSentTrack($sentTrack, offsetSeconds: 16);

        $I->assertSame(
            ['21:59:56 Late Program 1', '22:09:56 Late Program 2', '22:19:56 Late Program 3'],
            $this->upcomingQueue()
        );
    }

    /**
     * @before setupComplete
     */
    public function loopOnceShowStartingJustBeforeScheduleStartPlaysOnce(FunctionalTester $I): void
    {
        $I->wantTo('Play a loop once show only once when it starts a few seconds before its schedule.');

        $this->seedRecordedShow();
        $sentTrack = $this->buildQueueAfterSentTrack(nextTrackExpectedAt: '22:00:02');

        $this->startSentTrack($sentTrack, offsetSeconds: -6);

        $I->assertSame(
            ['21:59:56 Recorded Show', '22:29:56 Filler 1', '22:33:56 Filler 2'],
            $this->upcomingQueue()
        );

        $this->startNextQueuedTrack(startedAt: '21:59:56');

        $I->assertSame(
            ['22:29:56 Filler 1', '22:33:56 Filler 2', '22:37:56 Filler 3'],
            $this->upcomingQueue()
        );
    }

    /**
     * @before setupComplete
     */
    public function loopOnceGroupStartingJustBeforeScheduleStartPlaysOnce(FunctionalTester $I): void
    {
        $I->wantTo('Play a loop once group only once when it starts a few seconds before its schedule.');

        $this->seedRecordedShowGroup();
        $sentTrack = $this->buildQueueAfterSentTrack(nextTrackExpectedAt: '22:00:02');

        $this->startSentTrack($sentTrack, offsetSeconds: -6);

        $I->assertSame(
            ['21:59:56 Recorded Show', '22:29:56 Filler 1', '22:33:56 Filler 2'],
            $this->upcomingQueue()
        );

        $this->startNextQueuedTrack(startedAt: '21:59:56');

        $I->assertSame(
            ['22:29:56 Filler 1', '22:33:56 Filler 2', '22:37:56 Filler 3'],
            $this->upcomingQueue()
        );
    }

    /**
     * @before setupComplete
     */
    public function groupTrackSlidingPastToleranceLimitKeepsGroupTogether(FunctionalTester $I): void
    {
        $I->wantTo('Continue a group after its queued intro now starts 22 seconds before the group is scheduled.');

        $this->seedProgramGroup();
        $sentTrack = $this->buildQueueAfterSentTrack(nextTrackExpectedAt: '21:59:50');

        $I->assertSame(
            ['21:56:00 Sent Track', '21:59:50 Program Intro'],
            $this->upcomingQueue()
        );

        $this->startSentTrack($sentTrack, offsetSeconds: -12);

        $I->assertSame(
            ['21:59:38 Program Intro', '21:59:43 Program Song 1'],
            $this->upcomingQueue()
        );
    }

    /**
     * @before setupComplete
     */
    public function sentGroupTrackSlidingPastToleranceLimitKeepsGroupTogether(FunctionalTester $I): void
    {
        $I->wantTo('Continue a group after its sent intro now starts 22 seconds before the group is scheduled.');

        $this->seedProgramGroup();
        $sentTrack = $this->buildQueueAfterSentTrack(nextTrackExpectedAt: '21:59:50');

        $I->assertSame(
            ['21:56:00 Sent Track', '21:59:50 Program Intro'],
            $this->upcomingQueue()
        );

        $this->startSentTrack($sentTrack, offsetSeconds: -12, sendsNextTrack: true);

        $I->assertSame(
            ['21:59:38 Program Intro', '21:59:43 Program Song 1'],
            $this->upcomingQueue()
        );
    }

    /**
     * @before setupComplete
     */
    public function groupTrackAfterStationIdKeepsGroupTogether(FunctionalTester $I): void
    {
        $I->wantTo('Continue a group after a station ID that follows its intro, when both start early.');

        $this->seedProgramGroup();
        $this->seedStationId();
        $sentTrack = $this->buildQueueAfterSentTrack(nextTrackExpectedAt: '21:59:50');

        $I->assertSame(
            ['21:56:00 Sent Track', '21:59:50 Program Intro'],
            $this->upcomingQueue()
        );

        $this->startSentTrack($sentTrack, offsetSeconds: -12);

        $I->assertSame(
            ['21:59:38 Program Intro', '21:59:43 Station ID'],
            $this->upcomingQueue()
        );

        $this->startNextQueuedTrack(startedAt: '21:59:30');

        $I->assertSame(
            ['21:59:35 Station ID', '21:59:40 Program Song 1'],
            $this->upcomingQueue()
        );
    }

    /**
     * @before setupComplete
     */
    public function groupEndsAtScheduleEndWhenItsTracksStartEarly(FunctionalTester $I): void
    {
        $I->wantTo('End a group at its schedule end when its tracks start earlier than expected.');

        $this->seedProgramGroup(scheduleStart: 2100, scheduleEnd: 2200);
        $sentTrack = $this->buildQueueAfterSentTrack(nextTrackExpectedAt: '21:59:50');

        $this->startSentTrack($sentTrack, offsetSeconds: -12);

        $I->assertSame(
            ['21:59:38 Program Intro', '21:59:43 Program Song 1'],
            $this->upcomingQueue()
        );

        $this->startNextQueuedTrack(startedAt: '21:59:38');

        $I->assertSame(
            ['21:59:43 Program Song 1', '22:09:43 Filler 1'],
            $this->upcomingQueue()
        );
    }

    /**
     * @before setupComplete
     */
    public function groupTrackAfterPlayingIntroKeepsGroupTogether(FunctionalTester $I): void
    {
        $I->wantTo('Continue a group after its intro starts early with nothing queued after it.');

        $this->seedProgramGroup();
        $sentTrack = $this->buildQueueAfterSentTrack(nextTrackExpectedAt: '21:59:50');
        $this->startSentTrack($sentTrack, offsetSeconds: -12, sendsNextTrack: true);

        $this->clearUpcomingQueue();

        $I->assertSame(
            ['21:59:38 Program Intro'],
            $this->upcomingQueue()
        );

        $this->startNextQueuedTrack(startedAt: '21:59:38');

        $I->assertSame(
            ['21:59:43 Program Song 1', '22:09:43 Program Song 2'],
            $this->upcomingQueue()
        );
    }

    /**
     * @before setupComplete
     */
    public function groupTrackAfterIntroSentTwoTracksAheadKeepsGroupTogether(FunctionalTester $I): void
    {
        $I->wantTo('Continue a group after its intro, sent two tracks ahead, starts before the group is scheduled.');

        $this->seedProgramGroup();
        $sentTrack = $this->buildQueueAfterSentTrack(nextTrackExpectedAt: '21:59:50');

        $I->assertSame(
            ['21:56:00 Sent Track', '21:59:50 Program Intro'],
            $this->upcomingQueue()
        );

        // Liquidsoap fetches the intro while the track two before it still plays
        CarbonImmutable::setTestNow($this->at('21:54:00'));
        $this->sendNextTrack();

        $this->startSentTrack($sentTrack, offsetSeconds: -12);

        $I->assertSame(
            ['21:59:38 Program Intro', '21:59:43 Program Song 1'],
            $this->upcomingQueue()
        );
    }

    /**
     * @before setupComplete
     */
    public function groupTrackAfterIntroSentAtEarlyTrackStartKeepsGroupTogether(FunctionalTester $I): void
    {
        $I->wantTo('Continue a group after its intro is sent at the moment an earlier track starts early.');

        $this->seedProgramGroup(scheduleStart: 2204, scheduleEnd: 2304);
        $sentTrack = $this->buildQueueAfterSentTrack(nextTrackExpectedAt: '21:59:50');

        // Liquidsoap also fetches the filler, so two sent tracks wait while the current one plays
        CarbonImmutable::setTestNow($this->at('21:53:00'));
        $this->sendNextTrack();
        $this->buildQueue();

        $I->assertSame(
            ['21:56:00 Sent Track', '21:59:50 Filler 1', '22:03:50 Program Intro'],
            $this->upcomingQueue()
        );

        $this->startSentTrack($sentTrack, offsetSeconds: -12, sendsNextTrack: true);

        $I->assertSame(
            ['21:59:38 Filler 1', '22:03:38 Program Intro', '22:03:43 Program Song 1'],
            $this->upcomingQueue()
        );
    }

    /**
     * @before setupComplete
     */
    public function programAfterSkippedLongTrackStartsWithinItsSchedule(FunctionalTester $I): void
    {
        $I->wantTo('Start a program within its schedule after a long track followed by fillers is skipped.');

        $this->seedPlaylists(scheduleStart: 2200, scheduleEnd: 2230);
        $longTrack = $this->buildQueueAfterSentTrack(nextTrackExpectedAt: '22:56:00');
        $this->startSentTrack($longTrack, offsetSeconds: 0);

        $I->assertSame(
            ['22:56:00 Filler 1', '23:00:00 Filler 2', '23:04:00 Filler 3'],
            $this->upcomingQueue()
        );

        // The long track is skipped two minutes after it started
        $this->startNextQueuedTrack(startedAt: '21:58:00');

        $I->assertSame(
            ['22:02:00 Filler 2', '22:06:00 Filler 3', '22:10:00 Program 1'],
            $this->upcomingQueue()
        );
    }

    /**
     * @before setupComplete
     */
    public function trackBehindSentTrackOfItsScheduleKeepsItsPlace(FunctionalTester $I): void
    {
        $I->wantTo('Keep a queued track behind a sent track of its playlist when both now start before its schedule.');

        $this->seedProgramWithIntro();
        $sentTrack = $this->buildQueueAfterSentTrack(nextTrackExpectedAt: '21:59:50');

        $I->assertSame(
            ['21:56:00 Sent Track', '21:59:50 Program Intro', '21:59:55 Program 1'],
            $this->upcomingQueue()
        );

        $this->startSentTrack($sentTrack, offsetSeconds: -12, sendsNextTrack: true);

        $I->assertSame(
            ['21:59:38 Program Intro', '21:59:43 Program 1', '22:09:43 Program 2'],
            $this->upcomingQueue()
        );
    }

    /**
     * @before setupComplete
     */
    public function hourlyBlockIncludesShowScheduledToStartDuringTheBlock(FunctionalTester $I): void
    {
        $I->wantTo('Include a show in an hourly block that starts at 21:58 when the show is scheduled from 22:00.');

        $this->seedHourlyBlockWithLateShow();
        $this->buildQueueAfterSentTrack(nextTrackExpectedAt: '21:58:30');

        $I->assertSame(
            [
                '21:56:00 Sent Track',
                '21:58:30 Opener',
                '22:01:30 Opener Outro',
                '22:01:40 Late Show Recording',
                '22:11:40 Late Show Outro',
            ],
            $this->upcomingQueue()
        );
    }

    /**
     * @before setupComplete
     */
    public function loopOnceShowInHourlyBlockPlaysOnceWhenItsScheduleSpansTwoBlocks(FunctionalTester $I): void
    {
        $I->wantTo('Play a loop once show at the end of an hourly block only once when its schedule spans two blocks.');

        $this->seedHourlyBlockWithLoopOnceShow();
        $this->buildQueueAfterSentTrack(nextTrackExpectedAt: '21:58:30');

        $I->assertSame(
            [
                '21:56:00 Sent Track',
                '21:58:30 Opener',
                '22:01:30 Opener Outro',
                '22:01:40 Night Special',
            ],
            $this->upcomingQueue()
        );

        // Marks the show and the rows before it as played
        $this->startQueuedTrack('Night Special', startedAt: '22:01:40');

        $I->assertSame([], $this->upcomingQueue());

        $this->startTrackOutsideQueue('Late Track', startedAt: '22:54:30', length: 240);

        $I->assertSame(
            ['22:58:30 Opener', '23:01:30 Opener Outro'],
            $this->upcomingQueue()
        );
    }

    /**
     * @before setupComplete
     */
    public function programWithinScheduleByAutoCueHandOverIsPickedAndKept(FunctionalTester $I): void
    {
        $I->wantTo('Pick and keep a program track that starts within its schedule because of an AutoCue hand-over.');

        $this->enableAutoCue();
        $this->seedPlaylists(scheduleStart: 2100, scheduleEnd: 2200);

        $sentTrack = $this->queueSentTrack(endsAt: '22:00:10');
        $this->saveAutoCueHandOver($sentTrack, handsOverAt: '21:59:50');
        $this->buildQueue();

        $I->assertSame(
            ['21:56:00 Sent Track', '21:59:50 Program 1', '22:09:50 Filler 1'],
            $this->upcomingQueue()
        );

        $this->startSentTrack($sentTrack, offsetSeconds: 0);

        $I->assertSame(
            ['21:59:50 Program 1', '22:09:50 Filler 1', '22:13:50 Filler 2'],
            $this->upcomingQueue()
        );
    }

    /**
     * @before setupComplete
     */
    public function trackStartingTooEarlyAfterSavedAutoCueValuesIsReplaced(FunctionalTester $I): void
    {
        $I->wantTo('Replace a queued track that starts 16 seconds before its schedule once AutoCue values are saved.');

        $this->enableAutoCue();
        $this->seedPlaylists(scheduleStart: 2200, scheduleEnd: 2300);
        $sentTrack = $this->buildQueueAfterSentTrack(nextTrackExpectedAt: '22:00:02');

        $I->assertSame(
            ['21:56:00 Sent Track', '22:00:02 Program 1', '22:10:02 Program 2'],
            $this->upcomingQueue()
        );
        $I->assertEqualsWithDelta(242.0, $this->findQueuedTrack('Sent Track')->duration, 0.001);

        // Liquidsoap analyses the sent track after fetching it
        $this->saveAutoCueHandOver($sentTrack, handsOverAt: '21:59:44');
        $this->buildQueue();

        $I->assertSame(
            ['21:56:00 Sent Track', '21:59:44 Filler 1', '22:03:44 Program 1'],
            $this->upcomingQueue()
        );
        $I->assertEqualsWithDelta(227.0, $this->findQueuedTrack('Sent Track')->duration, 0.001);
    }

    private function seedPlaylists(int $scheduleStart, int $scheduleEnd): void
    {
        $this->disableCrossfade();
        $this->seedGeneralPlaylist();
        $this->seedProgram('Program', $scheduleStart, $scheduleEnd);

        $this->em->flush();
        $this->em->clear();
    }

    private function seedBackToBackPrograms(): void
    {
        $this->disableCrossfade();
        $this->seedGeneralPlaylist();
        $this->seedProgram('Early Program', 2100, 2200);
        $this->seedProgram('Late Program', 2200, 2300);

        $this->em->flush();
        $this->em->clear();
    }

    private function seedRecordedShow(): void
    {
        $this->disableCrossfade();
        $this->seedGeneralPlaylist();

        $show = $this->seedPlaylist('Recorded Show');
        $this->addMedia($show, 'Recorded Show', 1800);
        $this->addLoopOnceSchedule($show);

        $this->em->flush();
        $this->em->clear();
    }

    private function seedRecordedShowGroup(): void
    {
        $this->disableCrossfade();
        $this->seedGeneralPlaylist();

        $show = $this->seedPlaylist('Recorded Show');
        $this->addMedia($show, 'Recorded Show', 1800);

        $group = $this->seedPlaylist('Recorded Show Group', PlaylistSources::Playlists);
        $this->em->persist(new StationPlaylistGroup($show, $group));
        $this->addLoopOnceSchedule($group);

        $this->em->flush();
        $this->em->clear();
    }

    /**
     * A program group that starts with a short intro, like a station ident before a show.
     */
    private function seedProgramGroup(int $scheduleStart = 2200, int $scheduleEnd = 2300): void
    {
        $this->disableCrossfade();
        $this->buildOneQueueRowAtATime();
        $this->seedGeneralPlaylist();

        $group = $this->seedPlaylist('Program', PlaylistSources::Playlists);

        $intro = $this->seedPlaylist('Program Intro');
        $this->addMedia($intro, 'Program Intro', 5);

        $introMember = $this->addGroupMember($group, $intro, weight: 1);
        $introMember->consecutive_plays = 1;

        $songs = $this->seedPlaylist('Program Songs');
        foreach (range(1, 3) as $number) {
            $this->addMedia($songs, "Program Song {$number}", 600);
        }

        $songsMember = $this->addGroupMember($group, $songs, weight: 2);
        $songsMember->play_full_cycle = true;

        $schedule = $this->addSchedule($group, $scheduleStart, $scheduleEnd);
        $schedule->reset_queue_at_start = true;
        $schedule->reset_queue_recursive = true;

        $this->em->flush();
        $this->em->clear();
    }

    /**
     * A standalone program, outside of any playlist group, that starts with a short intro.
     */
    private function seedProgramWithIntro(): void
    {
        $this->disableCrossfade();
        $this->seedGeneralPlaylist();

        $program = $this->seedPlaylist('Program');
        $this->addMedia($program, 'Program Intro', 5);
        foreach (range(1, 2) as $number) {
            $this->addMedia($program, "Program {$number}", 600);
        }

        $this->addSchedule($program, 2200, 2300);

        $this->em->flush();
        $this->em->clear();
    }

    /**
     * A block played once per hour at minute 58 that ends with a show scheduled from 22:00,
     * the show being a block of its own with an outro.
     */
    private function seedHourlyBlockWithLateShow(): void
    {
        $this->disableCrossfade();

        $hourlyBlock = $this->seedHourlyBlock();

        $lateShow = $this->seedMergedGroup('Late Show');
        $this->addGroupMember($hourlyBlock, $lateShow, weight: 3);

        $recording = $this->seedPlaylist('Late Show Recording');
        $this->addMedia($recording, 'Late Show Recording', 600);
        $this->addGroupMember($lateShow, $recording, weight: 1);

        $outro = $this->seedPlaylist('Late Show Outro');
        $this->addMedia($outro, 'Late Show Outro', 10);
        $this->addGroupMember($lateShow, $outro, weight: 2);

        $schedule = $this->addSchedule($lateShow, 2200, 2230);
        $schedule->reset_queue_at_start = true;

        $this->em->flush();
        $this->em->clear();
    }

    /**
     * A block played once per hour at minute 58 that ends with a one track show,
     * scheduled to loop once from 22:00 to 23:59 so its schedule spans two blocks.
     */
    private function seedHourlyBlockWithLoopOnceShow(): void
    {
        $this->disableCrossfade();

        $hourlyBlock = $this->seedHourlyBlock();

        $show = $this->seedPlaylist('Night Special');
        $this->addMedia($show, 'Night Special', 600);
        $this->addGroupMember($hourlyBlock, $show, weight: 3);

        $schedule = $this->addSchedule($show, 2200, 2359);
        $schedule->loop_once = true;

        $this->em->flush();
        $this->em->clear();
    }

    /**
     * A block played once per hour at minute 58 that starts with an opener (180 s) and its outro (10 s).
     */
    private function seedHourlyBlock(): StationPlaylist
    {
        $hourlyBlock = $this->seedMergedGroup('Hourly Block');
        $hourlyBlock->type = PlaylistTypes::OncePerHour;
        $hourlyBlock->play_per_hour_minute = 58;

        $this->em->persist($hourlyBlock);
        $this->em->flush();

        $opener = $this->seedPlaylist('Opener');
        $this->addMedia($opener, 'Opener', 180);
        $this->addGroupMember($hourlyBlock, $opener, weight: 1);

        $openerOutro = $this->seedPlaylist('Opener Outro');
        $this->addMedia($openerOutro, 'Opener Outro', 10);
        $this->addGroupMember($hourlyBlock, $openerOutro, weight: 2);

        return $hourlyBlock;
    }

    /**
     * A station ID played once every two songs, last played just before the queue is built.
     */
    private function seedStationId(): void
    {
        $stationId = $this->seedPlaylist('Station ID');
        $stationId->type = PlaylistTypes::OncePerXSongs;
        $stationId->play_per_songs = 2;
        $stationId->avoid_duplicates = false;

        $this->em->persist($stationId);
        $this->em->flush();

        $media = $this->uploadMedia('Station ID', 5);
        $this->di->get(StationPlaylistMediaRepository::class)->addMediaToPlaylist($media, $stationId);

        $playedRow = StationQueue::fromMedia($this->getTestStation(), $media);
        $playedRow->playlist = $stationId;
        $playedRow->is_played = true;
        $playedRow->timestamp_cued = $this->at('21:48:00');
        $playedRow->timestamp_played = $this->at('21:48:00');

        $this->em->persist($playedRow);
        $this->em->flush();
        $this->em->clear();
    }

    private function addGroupMember(StationPlaylist $group, StationPlaylist $member, int $weight): StationPlaylistGroup
    {
        $membership = new StationPlaylistGroup($member, $group);
        $membership->weight = $weight;

        $this->em->persist($membership);

        return $membership;
    }

    /**
     * Next to the sent track only one upcoming row is built, so the row after it is only built
     * once the sent track actually started.
     */
    private function buildOneQueueRowAtATime(): void
    {
        $station = $this->getTestStation();

        $backendConfig = $station->backend_config;
        $backendConfig->autodj_queue_length = 2;
        $station->backend_config = $backendConfig;

        $this->em->persist($station);
        $this->em->flush();
    }

    private function buildQueueAfterSentTrack(string $nextTrackExpectedAt): StationQueue
    {
        $sentTrack = $this->queueSentTrack($nextTrackExpectedAt);
        $this->buildQueue();

        return $sentTrack;
    }

    /**
     * Starts the current track and queues a sent track after it, whose file ends at the given time.
     */
    private function queueSentTrack(string $endsAt): StationQueue
    {
        CarbonImmutable::setTestNow($this->at('21:52:00'));

        $currentTrack = $this->uploadMedia('Current Track', 240);
        $this->sendFeedback(['media_id' => (string) $currentTrack->id]);

        $sentTrackLength = $this->at(self::SENT_TRACK_EXPECTED_AT)->diffInSeconds($this->at($endsAt));
        $sentTrackMedia = $this->uploadMedia('Sent Track', $sentTrackLength);

        $sentTrack = StationQueue::fromMedia($this->getTestStation(), $sentTrackMedia);
        $sentTrack->sent_to_autodj = true;

        $this->em->persist($sentTrack);
        $this->em->flush();
        $this->em->clear();

        return $sentTrack;
    }

    /**
     * Saves AutoCue values for the sent track the way Liquidsoap does after analysing it.
     * It is cued in after 1 s and fades out over 3 s, the next track starts once the fade-out begins.
     */
    private function saveAutoCueHandOver(StationQueue $sentTrack, string $handsOverAt): void
    {
        $media = $sentTrack->media ?? throw new LogicException('The sent track has no media.');

        $this->di->get(SaveCacheCommand::class)->run(
            $this->getTestStation(),
            true,
            [
                'cache_key' => (string) new AutoCueCacheKey($media->id, $media->mtime),
                'data' => [
                    'cue_in' => 1.0,
                    'cue_out' => $this->at(self::SENT_TRACK_EXPECTED_AT)->diffInSeconds($this->at($handsOverAt)) + 4.0,
                    'fade_in' => 0.0,
                    'fade_out' => 3.0,
                ],
            ]
        );

        $this->em->clear();
    }

    /**
     * @return string[]
     */
    private function upcomingQueue(): array
    {
        $station = $this->getTestStation();
        $timezone = $station->getTimezoneObject();

        $upcomingQueue = [];
        foreach ($this->di->get(StationQueueRepository::class)->getUnplayedQueue($station) as $row) {
            $expectedPlayTime = $row->timestamp_played?->setTimezone($timezone)->format('H:i:s');
            $upcomingQueue[] = "{$expectedPlayTime} {$row->title}";
        }

        return $upcomingQueue;
    }

    private function startSentTrack(StationQueue $sentTrack, int $offsetSeconds, bool $sendsNextTrack = false): void
    {
        $this->startTrack(
            $sentTrack,
            $this->at(self::SENT_TRACK_EXPECTED_AT)->addSeconds($offsetSeconds),
            $sendsNextTrack
        );
    }

    private function startNextQueuedTrack(string $startedAt): void
    {
        $nextTrack = $this->di->get(StationQueueRepository::class)->getUnplayedQueue($this->getTestStation())[0];

        $this->startTrack($nextTrack, $this->at($startedAt));
    }

    private function startQueuedTrack(string $title, string $startedAt): void
    {
        $this->startTrack($this->findQueuedTrack($title), $this->at($startedAt));
    }

    private function findQueuedTrack(string $title): StationQueue
    {
        return array_find(
            $this->di->get(StationQueueRepository::class)->getUnplayedQueue($this->getTestStation()),
            static fn(StationQueue $row): bool => $row->title === $title
        ) ?? throw new LogicException("No unplayed queue row titled \"{$title}\".");
    }

    /**
     * Start a track that was not queued by the AutoDJ, the way the current track of the first build is started.
     */
    private function startTrackOutsideQueue(string $title, string $startedAt, float $length): void
    {
        CarbonImmutable::setTestNow($this->at($startedAt));

        $media = $this->uploadMedia($title, $length);
        $this->sendFeedback(['media_id' => (string) $media->id]);

        $this->buildQueue();
    }

    private function startTrack(StationQueue $track, CarbonImmutable $startedAt, bool $sendsNextTrack = false): void
    {
        CarbonImmutable::setTestNow($startedAt);

        // Liquidsoap fetches the next track when a track starts, before the queue is rebuilt
        if ($sendsNextTrack) {
            $this->sendNextTrack();
        }

        $this->sendFeedback([
            'media_id' => (string) $track->media?->id,
            'sq_id' => (string) $track->id,
        ]);

        $this->buildQueue();
    }

    private function sendNextTrack(): void
    {
        $this->di->get(Annotations::class)->annotateNextSong($this->getTestStation(), asAutoDj: true);
        $this->em->clear();
    }

    private function clearUpcomingQueue(): void
    {
        $this->di->get(StationQueueRepository::class)->clearUpcomingQueue($this->getTestStation());
        $this->em->clear();
    }

    private function disableCrossfade(): void
    {
        $station = $this->getTestStation();

        $backendConfig = $station->backend_config;
        $backendConfig->crossfade_type = CrossfadeModes::Disabled->value;
        $station->backend_config = $backendConfig;

        $this->em->persist($station);
        $this->em->flush();
    }

    private function enableAutoCue(): void
    {
        $station = $this->getTestStation();

        $backendConfig = $station->backend_config;
        $backendConfig->enable_auto_cue = true;
        $station->backend_config = $backendConfig;

        $this->em->persist($station);
        $this->em->flush();
    }

    private function seedGeneralPlaylist(): void
    {
        $general = $this->seedPlaylist('General');
        foreach (range(1, 3) as $number) {
            $this->addMedia($general, "Filler {$number}", 240);
        }
    }

    private function seedProgram(string $name, int $scheduleStart, int $scheduleEnd): void
    {
        $program = $this->seedPlaylist($name);
        foreach (range(1, 3) as $number) {
            $this->addMedia($program, "{$name} {$number}", 600);
        }

        $this->addSchedule($program, $scheduleStart, $scheduleEnd);
    }

    private function seedPlaylist(
        string $name,
        PlaylistSources $source = PlaylistSources::Songs
    ): StationPlaylist {
        $playlist = new StationPlaylist($this->getTestStation());
        $playlist->name = $name;
        $playlist->source = $source;
        $playlist->order = PlaylistOrders::Sequential;

        $this->em->persist($playlist);
        $this->em->flush();

        return $playlist;
    }

    private function seedMergedGroup(string $name): StationPlaylist
    {
        $group = $this->seedPlaylist($name, PlaylistSources::Playlists);
        $group->backend_options = [StationPlaylist::OPTION_MERGE];

        $this->em->persist($group);
        $this->em->flush();

        return $group;
    }

    private function addMedia(StationPlaylist $playlist, string $title, float $length): void
    {
        $media = $this->uploadMedia($title, $length);

        $this->di->get(StationPlaylistMediaRepository::class)->addMediaToPlaylist($media, $playlist);
        $this->em->flush();
    }

    private function addLoopOnceSchedule(StationPlaylist $playlist): void
    {
        $schedule = $this->addSchedule($playlist, 2200, 2300);
        $schedule->loop_once = true;
        $schedule->reset_queue_at_start = true;
    }

    private function addSchedule(StationPlaylist $playlist, int $startTime, int $endTime): StationSchedule
    {
        $schedule = new StationSchedule($playlist);
        $schedule->start_time = $startTime;
        $schedule->end_time = $endTime;

        $this->em->persist($schedule);

        return $schedule;
    }

    private function uploadMedia(string $title, float $length): StationMedia
    {
        $fileName = strtolower(str_replace(' ', '-', $title));

        $media = $this->uploadTestSong("{$fileName}.mp3");
        $media->artist = $title;
        $media->title = $title;
        $media->text = null;
        $media->updateMetaFields();
        $media->length = $length;

        $this->em->persist($media);
        $this->em->flush();

        return $media;
    }

    private function sendFeedback(array $payload): void
    {
        $this->di->get(FeedbackCommand::class)->run($this->getTestStation(), true, $payload);
        $this->em->clear();
    }

    private function buildQueue(): void
    {
        $this->di->get(Queue::class)->buildQueue($this->getTestStation());
        $this->em->clear();
    }

    private function at(string $time): CarbonImmutable
    {
        $day = self::DAY;

        return CarbonImmutable::parse("{$day} {$time}", $this->getTestStation()->timezone);
    }
}
