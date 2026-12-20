<?php

declare(strict_types=1);

namespace Unit\AutoDJ;

use App\Tests\AutoDJ\DumpLoader;
use App\Tests\AutoDJ\InMemoryAutoDjHarness;
use App\Tests\AutoDJ\InMemoryAutoDjHarnessFactory;
use App\Tests\AutoDJ\Scenario\ScenarioRuntime;
use App\Utilities\DateRange;
use Carbon\CarbonImmutable;
use Codeception\Test\Unit;

/**
 * Test for Scheduler::isPlaylistFullyCoveredByGroupSchedule() and
 * Scheduler::isPlaylistCoveredByGroupScheduleAt(), which drive the "plays via its
 * group during this window" badge in the station Schedule View and the suppression
 * of a member's standalone play while an ancestor group is schedule-active.
 * Also covers Scheduler::isPlaylistScheduledToPlayNow() for standalone play.
 */
final class PlaylistGroupScheduleCoverageTest extends Unit
{
    private function createHarness(string $dumpName = 'scheduling/group-schedule-coverage'): InMemoryAutoDjHarness
    {
        return (new InMemoryAutoDjHarnessFactory())->create(
            DumpLoader::loadDump($dumpName),
            ScenarioRuntime::fromArray([])
        );
    }

    private function createWindow(string $start, string $end): DateRange
    {
        return new DateRange(
            CarbonImmutable::parse($start),
            CarbonImmutable::parse($end)
        );
    }

    public function testMemberScheduledOutsideGroupWindowDoesNotPlayViaGroup(): void
    {
        $harness = $this->createHarness();
        $playlist = $harness->entities->playlistForRef('outside');

        self::assertFalse(
            $harness->scheduler->isPlaylistFullyCoveredByGroupSchedule(
                $playlist,
                $this->createWindow('2018-01-15T03:00:00+00:00', '2018-01-15T04:00:00+00:00')
            )
        );
    }

    public function testMemberScheduledInsideGroupWindowPlaysViaGroup(): void
    {
        $harness = $this->createHarness();
        $playlist = $harness->entities->playlistForRef('inside');

        self::assertTrue(
            $harness->scheduler->isPlaylistFullyCoveredByGroupSchedule(
                $playlist,
                $this->createWindow('2018-01-15T12:15:00+00:00', '2018-01-15T12:45:00+00:00')
            )
        );
    }

    public function testStandalonePlaylistNeverPlaysViaGroup(): void
    {
        $harness = $this->createHarness();
        $playlist = $harness->entities->playlistForRef('standalone');

        self::assertFalse(
            $harness->scheduler->isPlaylistFullyCoveredByGroupSchedule(
                $playlist,
                $this->createWindow('2018-01-15T03:00:00+00:00', '2018-01-15T04:00:00+00:00')
            )
        );
    }

    public function testMemberOfUnscheduledGroupAlwaysPlaysViaGroup(): void
    {
        $harness = $this->createHarness();
        $playlist = $harness->entities->playlistForRef('open_member');

        self::assertTrue(
            $harness->scheduler->isPlaylistFullyCoveredByGroupSchedule(
                $playlist,
                $this->createWindow('2018-01-15T03:00:00+00:00', '2018-01-15T04:00:00+00:00')
            )
        );
    }

    public function testDeeplyNestedMemberOutsideAncestorWindowDoesNotPlayViaGroup(): void
    {
        $harness = $this->createHarness();
        $playlist = $harness->entities->playlistForRef('deep_member');

        self::assertFalse(
            $harness->scheduler->isPlaylistFullyCoveredByGroupSchedule(
                $playlist,
                $this->createWindow('2018-01-15T03:00:00+00:00', '2018-01-15T04:00:00+00:00')
            )
        );
    }

    public function testMemberIsCoveredAtInstantInsideGroupWindow(): void
    {
        $harness = $this->createHarness();
        $playlist = $harness->entities->playlistForRef('inside');

        self::assertTrue(
            $harness->scheduler->isPlaylistCoveredByGroupScheduleAt(
                $playlist,
                CarbonImmutable::parse('2018-01-15T12:30:00+00:00')
            )
        );
    }

    public function testMemberIsNotCoveredAtInstantOutsideGroupWindow(): void
    {
        $harness = $this->createHarness();
        $playlist = $harness->entities->playlistForRef('inside');

        self::assertFalse(
            $harness->scheduler->isPlaylistCoveredByGroupScheduleAt(
                $playlist,
                CarbonImmutable::parse('2018-01-15T03:30:00+00:00')
            )
        );
    }

    public function testMemberOfDisabledGroupDoesNotPlayViaGroup(): void
    {
        $harness = $this->createHarness();
        $harness->entities->playlistForRef('grp')->is_enabled = false;
        $playlist = $harness->entities->playlistForRef('inside');

        self::assertFalse(
            $harness->scheduler->isPlaylistFullyCoveredByGroupSchedule(
                $playlist,
                $this->createWindow('2018-01-15T12:15:00+00:00', '2018-01-15T12:45:00+00:00')
            )
        );
    }

    public function testMemberBelowDisabledAncestorIsNotCoveredAtInstant(): void
    {
        $harness = $this->createHarness();
        $harness->entities->playlistForRef('top_grp')->is_enabled = false;
        $playlist = $harness->entities->playlistForRef('deep_member');

        self::assertFalse(
            $harness->scheduler->isPlaylistCoveredByGroupScheduleAt(
                $playlist,
                CarbonImmutable::parse('2018-01-15T12:30:00+00:00')
            )
        );
    }

    public function testCoveredMemberIsNotScheduledToPlayStandalone(): void
    {
        $harness = $this->createHarness();
        $playlist = $harness->entities->playlistForRef('inside');
        $now = CarbonImmutable::parse('2018-01-15T12:30:00+00:00');

        self::assertTrue($harness->scheduler->isPlaylistScheduledToPlayNow($playlist, $now));
        self::assertFalse($harness->scheduler->isPlaylistScheduledToPlayNow($playlist, $now, standalone: true));
    }

    public function testMemberWithoutScheduleItemsIsNotScheduledToPlayStandalone(): void
    {
        $harness = $this->createHarness();
        $playlist = $harness->entities->playlistForRef('mid_grp');
        $now = CarbonImmutable::parse('2018-01-15T03:30:00+00:00');

        self::assertTrue($harness->scheduler->isPlaylistScheduledToPlayNow($playlist, $now));
        self::assertFalse($harness->scheduler->isPlaylistScheduledToPlayNow($playlist, $now, standalone: true));
    }

    public function testMemberWithOnlyGroupOnlyItemsIsNotScheduledToPlayStandalone(): void
    {
        $harness = $this->createHarness('queuing/group-member-only-via-groups');
        $playlist = $harness->entities->playlistForRef('ads');
        $now = CarbonImmutable::parse('2018-01-15T09:00:00+00:00');

        self::assertTrue($harness->scheduler->isPlaylistScheduledToPlayNow($playlist, $now));
        self::assertFalse($harness->scheduler->isPlaylistScheduledToPlayNow($playlist, $now, standalone: true));
    }

    public function testMemberIsScheduledToPlayStandaloneOnlyThroughItemsWithoutGroupOnlyFlag(): void
    {
        $harness = $this->createHarness('queuing/group-member-only-via-groups-mixed-items');
        $playlist = $harness->entities->playlistForRef('ads');

        self::assertTrue(
            $harness->scheduler->isPlaylistScheduledToPlayNow(
                $playlist,
                CarbonImmutable::parse('2018-01-15T08:30:00+00:00'),
                standalone: true
            )
        );
        self::assertFalse(
            $harness->scheduler->isPlaylistScheduledToPlayNow(
                $playlist,
                CarbonImmutable::parse('2018-01-15T12:00:00+00:00'),
                standalone: true
            )
        );
    }

    public function testGroupOnlyFlagHasNoEffectOutsideGroups(): void
    {
        $harness = $this->createHarness('queuing/group-member-only-via-groups');
        $playlist = $harness->entities->playlistForRef('promo');

        self::assertCount(1, $playlist->getStandaloneScheduleItems());
        self::assertTrue(
            $harness->scheduler->isPlaylistScheduledToPlayNow(
                $playlist,
                CarbonImmutable::parse('2018-01-15T05:30:00+00:00'),
                standalone: true
            )
        );
    }
}
