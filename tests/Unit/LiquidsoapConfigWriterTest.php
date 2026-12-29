<?php

declare(strict_types=1);

namespace Unit;

use App\Event\Radio\WriteLiquidsoapConfiguration;
use App\Radio\Backend\Liquidsoap\ConfigWriter;
use App\Tests\AutoDJ\InMemoryEntityHydrator;
use App\Tests\AutoDJ\Scenario\ScenarioRuntime;
use App\Tests\Module;
use Codeception\Test\Unit;
use UnitTester;

final class LiquidsoapConfigWriterTest extends Unit
{
    protected UnitTester $tester;

    private ConfigWriter $configWriter;

    public function testMemberIsOnlySwitchedThroughScheduleItemsWithoutGroupOnlyFlag(): void
    {
        $configuration = $this->writePlaylistConfiguration();

        self::assertStringContainsString('({ 8h0m-10h0m }, ', $configuration);
        self::assertStringNotContainsString('9h0m-20h0m', $configuration);
    }

    public function testMemberWithOnlyGroupOnlyItemsIsNotSwitched(): void
    {
        self::assertStringNotContainsString('5h0m-6h0m', $this->writePlaylistConfiguration());
    }

    public function testGroupOnlyFlagHasNoEffectOutsideGroups(): void
    {
        self::assertStringContainsString('({ 14h0m-15h0m }, ', $this->writePlaylistConfiguration());
    }

    public function testRemoteMemberWithOnlyGroupOnlyItemsIsNotTheFallback(): void
    {
        $configuration = $this->writePlaylistConfiguration();

        self::assertStringNotContainsString('16h0m-17h0m', $configuration);
        self::assertStringNotContainsString('fallback_remote_url', $configuration);
    }

    protected function _inject(Module $testsModule): void
    {
        $this->configWriter = $testsModule->container->get(ConfigWriter::class);
    }

    private function writePlaylistConfiguration(): string
    {
        $entities = (new InMemoryEntityHydrator())->hydrate(
            [
                'station' => [
                    'timezone' => 'UTC',
                    'backend_config' => [
                        'use_manual_autodj' => true,
                    ],
                ],
                'playlists' => [
                    $this->playlist('grp', 'playlists', members: ['mixed', 'flagged', 'remote']),
                    $this->playlist('mixed', 'songs', schedules: [
                        $this->schedule(800, 1000, false),
                        $this->schedule(900, 2000, true),
                    ]),
                    $this->playlist('flagged', 'songs', schedules: [
                        $this->schedule(500, 600, true),
                    ]),
                    $this->playlist('lone', 'songs', schedules: [
                        $this->schedule(1400, 1500, true),
                    ]),
                    $this->playlist('remote', 'remote_url', schedules: [
                        $this->schedule(1600, 1700, true),
                    ]),
                ],
            ],
            ScenarioRuntime::fromArray([])
        );

        $station = $entities->station;
        $station->radio_base_dir = '/var/azuracast/stations/liquidsoap_config_writer_test';

        $event = new WriteLiquidsoapConfiguration($station, forEditing: true);
        $this->configWriter->writePlaylistConfiguration($event);

        return $event->buildConfiguration();
    }

    /**
     * @param array<array<string, mixed>> $schedules
     * @param string[] $members
     * @return array<string, mixed>
     */
    private function playlist(string $ref, string $source, array $schedules = [], array $members = []): array
    {
        return [
            'ref' => $ref,
            'name' => "Playlist {$ref}",
            'config' => [
                'type' => 'default',
                'source' => $source,
                'order' => 'sequential',
                'remote_url' => ($source === 'remote_url') ? 'https://stream.example.com/live' : null,
                'remote_type' => 'stream',
            ],
            'schedules' => $schedules,
            'members' => array_map(
                static fn(string $memberRef): array => ['playlist_ref' => $memberRef],
                $members
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function schedule(int $startTime, int $endTime, bool $playOnlyViaGroups): array
    {
        return [
            'start_time' => $startTime,
            'end_time' => $endTime,
            'play_only_via_groups' => $playOnlyViaGroups,
        ];
    }
}
