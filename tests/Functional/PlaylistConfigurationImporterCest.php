<?php

declare(strict_types=1);

namespace Functional;

use App\Entity\StationPlaylist;
use App\Entity\StationPlaylistGroup;
use App\Service\PlaylistConfiguration\PlaylistConfigurationExporter;
use App\Service\PlaylistConfiguration\PlaylistConfigurationImporter;
use FunctionalTester;

final class PlaylistConfigurationImporterCest extends CestAbstract
{
    /**
     * @before setupComplete
     */
    public function duplicateMemberRowsSharePreserveQueueOnRecursiveReset(FunctionalTester $I): void
    {
        $I->wantTo('Exempt every row of a duplicated member from nested resets when one of its rows is exempt.');

        $importer = $this->di->get(PlaylistConfigurationImporter::class);

        $summary = $importer->import(
            [
                'schema_version' => 1,
                'type' => 'station',
                'playlists' => [
                    $this->songsPlaylist('songs', 'Songs'),
                    $this->songsPlaylist('other_songs', 'Other Songs'),
                    [
                        'ref' => 'group',
                        'name' => 'Group',
                        'config' => [
                            'type' => 'default',
                            'source' => 'playlists',
                            'order' => 'shuffle',
                        ],
                        'members' => [
                            [
                                'playlist_ref' => 'songs',
                                'weight' => 1,
                            ],
                            [
                                'playlist_ref' => 'songs',
                                'weight' => 2,
                                'preserve_queue_on_recursive_reset' => true,
                            ],
                            [
                                'playlist_ref' => 'other_songs',
                                'weight' => 3,
                            ],
                        ],
                    ],
                ],
            ],
            $this->getTestStation()
        );

        $groupId = $summary->playlistsByRef['group']->id;

        $this->em->clear();

        $memberRows = $this->em->getRepository(StationPlaylistGroup::class)->findBy(
            ['playlist_group' => $groupId],
            ['weight' => 'ASC']
        );

        $I->assertSame(
            [true, true, false],
            array_map(
                static fn(StationPlaylistGroup $memberRow): bool => $memberRow->preserve_queue_on_recursive_reset,
                $memberRows
            )
        );
    }

    /**
     * @before setupComplete
     */
    public function keepPlayOnlyViaGroupsThroughImportAndExport(FunctionalTester $I): void
    {
        $I->wantTo('Keep the play only via playlist groups option of schedule items through import and export.');

        $summary = $this->di->get(PlaylistConfigurationImporter::class)->import(
            [
                'schema_version' => 1,
                'type' => 'station',
                'playlists' => [
                    [
                        ...$this->songsPlaylist('songs', 'Songs'),
                        'schedules' => [
                            [
                                'start_time' => 900,
                                'end_time' => 1000,
                                'play_only_via_groups' => true,
                            ],
                            [
                                'start_time' => 1400,
                                'end_time' => 1500,
                            ],
                        ],
                    ],
                ],
            ],
            $this->getTestStation()
        );

        $playlistId = $summary->playlistsByRef['songs']->id;

        $this->em->clear();

        $playlist = $this->em->find(StationPlaylist::class, $playlistId);
        $I->assertNotNull($playlist);

        $export = $this->di->get(PlaylistConfigurationExporter::class)->exportPlaylist($playlist);

        $playOnlyViaGroupsByStartTime = [];
        foreach ($export->playlistEntries[0]->schedules as $schedule) {
            $playOnlyViaGroupsByStartTime[$schedule->startTime] = $schedule->jsonSerialize()['play_only_via_groups'];
        }
        ksort($playOnlyViaGroupsByStartTime);

        $I->assertSame([900 => true, 1400 => false], $playOnlyViaGroupsByStartTime);
    }

    /**
     * @return array<string, mixed>
     */
    private function songsPlaylist(string $ref, string $name): array
    {
        return [
            'ref' => $ref,
            'name' => $name,
            'config' => [
                'type' => 'default',
                'source' => 'songs',
                'order' => 'shuffle',
            ],
        ];
    }
}
