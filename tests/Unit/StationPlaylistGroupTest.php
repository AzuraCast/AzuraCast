<?php

declare(strict_types=1);

namespace Unit;

use App\Entity\Enums\PlaylistOrders;
use App\Entity\Enums\PlaylistSources;
use App\Entity\Station;
use App\Entity\StationPlaylist;
use App\Entity\StationPlaylistGroup;
use Codeception\Test\Unit;
use ReflectionProperty;

final class StationPlaylistGroupTest extends Unit
{
    public function testMergedMemberRefusesPlayFullCycle(): void
    {
        $member = $this->createSongsMember(merged: true);

        $member->play_full_cycle = true;

        self::assertFalse($member->supportsPlayFullCycle());
        self::assertFalse($member->play_full_cycle);
        self::assertFalse($this->getStoredPlayFullCycle($member));
    }

    public function testStoredPlayFullCycleIsIgnoredWhileMemberIsMerged(): void
    {
        $member = $this->createSongsMember(merged: false);
        $member->play_full_cycle = true;

        self::assertTrue($member->play_full_cycle);

        $member->playlist->backend_options = [StationPlaylist::OPTION_MERGE];

        self::assertFalse($member->play_full_cycle);
        self::assertTrue($this->getStoredPlayFullCycle($member));

        $member->playlist->backend_options = [];

        self::assertTrue($member->play_full_cycle);
    }

    private function createSongsMember(bool $merged): StationPlaylistGroup
    {
        $station = new Station();

        $playlist = new StationPlaylist($station);
        $playlist->source = PlaylistSources::Songs;
        $playlist->order = PlaylistOrders::Sequential;
        $playlist->backend_options = $merged ? [StationPlaylist::OPTION_MERGE] : [];

        $group = new StationPlaylist($station);
        $group->source = PlaylistSources::Playlists;

        return new StationPlaylistGroup($playlist, $group);
    }

    private function getStoredPlayFullCycle(StationPlaylistGroup $member): bool
    {
        return (bool)(new ReflectionProperty(StationPlaylistGroup::class, 'play_full_cycle'))
            ->getRawValue($member);
    }
}
