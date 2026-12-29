<?php

declare(strict_types=1);

namespace Unit\AutoDJ;

use App\Entity\Enums\StorageLocationAdapters;
use App\Entity\Enums\StorageLocationTypes;
use App\Entity\Song;
use App\Entity\SongHistory;
use App\Entity\Station;
use App\Entity\StationMedia;
use App\Entity\StationMediaComputedAutoCue;
use App\Entity\StationQueue;
use App\Entity\StorageLocation;
use App\Radio\AutoDJ\ExpectedPlayTime;
use App\Radio\Enums\CrossfadeModes;
use App\Utilities\Time;
use Carbon\CarbonImmutable;
use Codeception\Test\Unit;
use ReflectionProperty;

/**
 * Tests the play time the AutoDJ queue expects for the track after a queued one.
 *
 * Tracks with cue points must hand over to the next track at the same point Liquidsoap does.
 */
final class ExpectedPlayTimeTest extends Unit
{
    private const float LENGTH = 257.9;

    private const array COMPUTED_VALUES = [
        'cue_in' => 0.4,
        'cue_out' => 250.1,
        'fade_in' => 0.2,
        'fade_out' => 3.2,
    ];

    public function testAutoCueTrackHandsOverWhenItsFadeOutBegins(): void
    {
        $station = $this->createStation(autoCue: true);
        $queueRow = StationQueue::fromMedia($station, $this->createMedia(self::COMPUTED_VALUES));

        self::assertEqualsWithDelta(249.7, $queueRow->duration, 0.0001);
        $this->assertNextTrackStartsAfter(246.5, $station, $queueRow);
    }

    public function testAutoCueTrackHandsOverAtStartNext(): void
    {
        $station = $this->createStation(autoCue: true);
        $queueRow = StationQueue::fromMedia(
            $station,
            $this->createMedia([...self::COMPUTED_VALUES, 'start_next' => 245.0])
        );

        $this->assertNextTrackStartsAfter(244.6, $station, $queueRow);
    }

    public function testAutoCueTrackHandsOverWhenFadeOutBeginsBeforeStartNext(): void
    {
        $station = $this->createStation(autoCue: true);
        $queueRow = StationQueue::fromMedia(
            $station,
            $this->createMedia([...self::COMPUTED_VALUES, 'start_next' => 248.0])
        );

        $this->assertNextTrackStartsAfter(246.5, $station, $queueRow);
    }

    public function testExpiredComputedValuesPredictANewAnalysis(): void
    {
        $station = $this->createStation(autoCue: true);
        $queueRow = StationQueue::fromMedia(
            $station,
            $this->createMedia(self::COMPUTED_VALUES, Time::nowUtc()->subDays(30)->getTimestamp())
        );

        self::assertEqualsWithDelta(249.7, $queueRow->duration, 0.0001);
        $this->assertNextTrackStartsAfter(246.5, $station, $queueRow);
    }

    public function testExpiredComputedValuesPredictANewAnalysisWithOnlyAManualAmplify(): void
    {
        $station = $this->createStation(autoCue: true);
        $media = $this->createMedia(self::COMPUTED_VALUES, Time::nowUtc()->subDays(30)->getTimestamp());
        $media->extra_metadata = ['amplify' => -3.0];

        $queueRow = StationQueue::fromMedia($station, $media);

        self::assertEqualsWithDelta(249.7, $queueRow->duration, 0.0001);
        $this->assertNextTrackStartsAfter(246.5, $station, $queueRow);
    }

    public function testExpiredComputedValuesAreIgnoredWithManualCuePoints(): void
    {
        $station = $this->createStation(autoCue: true);
        $media = $this->createMedia(self::COMPUTED_VALUES, Time::nowUtc()->subDays(30)->getTimestamp());
        $media->extra_metadata = ['cue_in' => 1.0];

        $queueRow = StationQueue::fromMedia($station, $media);

        self::assertEqualsWithDelta(256.9, $queueRow->duration, 0.0001);
        $this->assertNextTrackStartsAfter(256.9, $station, $queueRow);
    }

    public function testComputedValuesOfAnOlderFileVersionAreIgnored(): void
    {
        $station = $this->createStation(autoCue: true);
        $media = $this->createMedia(self::COMPUTED_VALUES);
        $media->mtime += 10;

        $queueRow = StationQueue::fromMedia($station, $media);

        self::assertEqualsWithDelta(self::LENGTH, $queueRow->duration, 0.0001);
        $this->assertNextTrackStartsAfter(self::LENGTH, $station, $queueRow);
    }

    public function testStationWithoutAutoCueIgnoresComputedValues(): void
    {
        $station = $this->createStation(autoCue: false);
        $queueRow = StationQueue::fromMedia($station, $this->createMedia(self::COMPUTED_VALUES));

        self::assertEqualsWithDelta(self::LENGTH, $queueRow->duration, 0.0001);
        $this->assertNextTrackStartsAfter(self::LENGTH - 3.0, $station, $queueRow);
    }

    public function testManualCuePointsWinOverComputedOnes(): void
    {
        $station = $this->createStation(autoCue: true);
        $media = $this->createMedia(self::COMPUTED_VALUES);
        $media->extra_metadata = ['cue_out' => 240.0];

        $queueRow = StationQueue::fromMedia($station, $media);

        self::assertEqualsWithDelta(239.6, $queueRow->duration, 0.0001);
        $this->assertNextTrackStartsAfter(236.4, $station, $queueRow);
    }

    public function testTrackWithCuePointsOverlapsByItsFadeOutInsteadOfTheStationCrossfade(): void
    {
        $station = $this->createStation(autoCue: false);
        $media = $this->createMedia();
        $media->extra_metadata = ['cue_in' => 1.0, 'cue_out' => 200.0];

        $queueRow = StationQueue::fromMedia($station, $media);

        self::assertEqualsWithDelta(199.0, $queueRow->duration, 0.0001);
        $this->assertNextTrackStartsAfter(197.0, $station, $queueRow);
    }

    public function testFadeOutLongerThanTheCueOutIsIgnored(): void
    {
        $station = $this->createStation(autoCue: false, crossfadeType: CrossfadeModes::Disabled);
        $media = $this->createMedia();
        $media->length = 6.0;
        $media->extra_metadata = ['cue_out' => 5.0, 'fade_out' => 10.0];

        $this->assertNextTrackStartsAfter(5.0, $station, StationQueue::fromMedia($station, $media));
    }

    public function testRowWithoutMediaOverlapsByTheStationCrossfade(): void
    {
        $station = $this->createStation(autoCue: false);
        $queueRow = new StationQueue($station, Song::createFromText('Remote Playlist URL'));
        $queueRow->duration = 100.0;

        $this->assertNextTrackStartsAfter(97.0, $station, $queueRow);
    }

    public function testHistoryTakesTheLengthFromValuesComputedAfterQueueing(): void
    {
        $station = $this->createStation(autoCue: true);
        $media = $this->createMedia();

        $queueRow = StationQueue::fromMedia($station, $media);
        self::assertEqualsWithDelta(self::LENGTH, $queueRow->duration, 0.0001);

        $this->setComputedValues($media, self::COMPUTED_VALUES, Time::nowUtc()->getTimestamp());

        self::assertEqualsWithDelta(249.7, SongHistory::fromQueue($queueRow)->duration, 0.0001);
    }

    private function createStation(
        bool $autoCue,
        CrossfadeModes $crossfadeType = CrossfadeModes::Normal
    ): Station {
        $station = new Station();
        $station->backend_config = [
            'enable_auto_cue' => $autoCue,
            'crossfade_type' => $crossfadeType->value,
            'crossfade' => 2.0,
        ];

        return $station;
    }

    /**
     * @param array<string, float> $computedValues
     */
    private function createMedia(array $computedValues = [], ?int $computedAt = null): StationMedia
    {
        $media = new StationMedia(
            new StorageLocation(StorageLocationTypes::StationMedia, StorageLocationAdapters::Local),
            'song.mp3'
        );
        $media->title = 'Song';
        $media->artist = 'Artist';
        $media->length = self::LENGTH;

        if ($computedValues !== []) {
            $this->setComputedValues($media, $computedValues, $computedAt ?? Time::nowUtc()->getTimestamp());
        }

        return $media;
    }

    /**
     * @param array<string, float> $computedValues
     */
    private function setComputedValues(StationMedia $media, array $computedValues, int $computedAt): void
    {
        $computedAutoCue = StationMediaComputedAutoCue::fromComputedValues($media->mtime, $computedValues);
        $computedAutoCue->computed_at = $computedAt;

        new ReflectionProperty(StationMedia::class, 'computed_auto_cue_raw')
            ->setValue($media, $computedAutoCue->toArray());
    }

    private function assertNextTrackStartsAfter(
        float $expectedSeconds,
        Station $station,
        StationQueue $queueRow
    ): void {
        $playTime = CarbonImmutable::parse('2026-01-01 12:00:00', 'UTC');

        self::assertEqualsWithDelta(
            $expectedSeconds,
            $playTime->diffInSeconds(ExpectedPlayTime::afterTrack($station, $playTime, $queueRow)),
            0.001
        );
    }
}
