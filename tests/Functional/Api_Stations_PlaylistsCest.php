<?php

declare(strict_types=1);

namespace Functional;

use App\Entity\Enums\PlaylistOrders;
use App\Entity\Enums\PlaylistSources;
use App\Entity\Enums\PlaylistTypes;
use App\Utilities\Types;
use FunctionalTester;

class Api_Stations_PlaylistsCest extends CestAbstract
{
    /**
     * @before login
     */
    public function managePlaylists(FunctionalTester $I): void
    {
        $I->wantTo('Manage station playlists via API.');

        $station = $this->getTestStation();

        $this->testCrudApi(
            $I,
            '/api/station/' . $station->id . '/playlists',
            [
                'name' => 'General Rotation Playlist',
                'source' => PlaylistSources::Songs->value,
                'type' => PlaylistTypes::Standard->value,
                'weight' => 5,
            ],
            [
                'name' => 'Modified Playlist',
                'type' => PlaylistTypes::Advanced->value,
            ]
        );
    }

    /**
     * @before login
     */
    public function filterPlaylists(FunctionalTester $I): void
    {
        $I->wantTo('Filter station playlists by source, type and order via API.');

        $station = $this->getTestStation();
        $listUrl = '/api/station/' . $station->id . '/playlists';

        $this->clearPlaylists($I, $listUrl);

        $this->createPlaylist($I, $listUrl, [
            'name' => 'Alpha Songs Shuffle',
            'source' => PlaylistSources::Songs->value,
            'type' => PlaylistTypes::Standard->value,
            'order' => PlaylistOrders::Shuffle->value,
        ]);

        $this->createPlaylist($I, $listUrl, [
            'name' => 'Bravo Songs Hourly',
            'source' => PlaylistSources::Songs->value,
            'type' => PlaylistTypes::OncePerHour->value,
            'order' => PlaylistOrders::Sequential->value,
        ]);

        $this->createPlaylist(
            $I,
            $listUrl,
            [
                'name' => 'Charlie Requests Random',
                'source' => PlaylistSources::Requests->value,
                'order' => PlaylistOrders::Random->value,
            ],
            [
                'name' => 'Charlie Requests Random',
                'source' => PlaylistSources::Requests->value,
                'type' => PlaylistTypes::Standard->value,
                'order' => PlaylistOrders::Random->value,
            ]
        );

        $this->createPlaylist(
            $I,
            $listUrl,
            [
                'name' => 'Delta Remote Random',
                'source' => PlaylistSources::RemoteUrl->value,
                'order' => PlaylistOrders::Random->value,
            ],
            [
                'name' => 'Delta Remote Random',
                'source' => PlaylistSources::RemoteUrl->value,
                'type' => PlaylistTypes::Standard->value,
                'order' => PlaylistOrders::Random->value,
            ]
        );

        $all = [
            'Alpha Songs Shuffle',
            'Bravo Songs Hourly',
            'Charlie Requests Random',
            'Delta Remote Random',
        ];

        $this->seePlaylists($I, $listUrl, [], $all);

        $this->seePlaylists(
            $I,
            $listUrl,
            ['filter' => ['source' => PlaylistSources::Songs->value]],
            ['Alpha Songs Shuffle', 'Bravo Songs Hourly']
        );

        $this->seePlaylists(
            $I,
            $listUrl,
            ['filter' => ['type' => PlaylistTypes::OncePerHour->value]],
            ['Bravo Songs Hourly']
        );

        $this->seePlaylists(
            $I,
            $listUrl,
            ['filter' => ['order' => PlaylistOrders::Random->value]],
            ['Charlie Requests Random', 'Delta Remote Random']
        );

        $this->seePlaylists(
            $I,
            $listUrl,
            [
                'filter' => [
                    'source' => [
                        PlaylistSources::Songs->value,
                        PlaylistSources::Requests->value,
                    ],
                ],
            ],
            ['Alpha Songs Shuffle', 'Bravo Songs Hourly', 'Charlie Requests Random']
        );

        $this->seePlaylists(
            $I,
            $listUrl,
            [
                'filter' => [
                    'source' => PlaylistSources::Songs->value,
                    'type' => PlaylistTypes::Standard->value,
                ],
            ],
            ['Alpha Songs Shuffle']
        );

        $this->seePlaylists(
            $I,
            $listUrl,
            [
                'filter' => [
                    'source' => PlaylistSources::Requests->value,
                    'type' => PlaylistTypes::OncePerHour->value,
                ],
            ],
            []
        );

        $this->seePlaylists($I, $listUrl, ['filter' => ['foo' => 'bar']], $all);
        $this->seePlaylists(
            $I,
            $listUrl,
            [
                'filter' => [
                    'foo' => 'bar',
                    'source' => PlaylistSources::Songs->value,
                ],
            ],
            ['Alpha Songs Shuffle', 'Bravo Songs Hourly']
        );

        $this->seePlaylists($I, $listUrl, ['filter' => ['source' => '']], $all);
        $this->seePlaylists(
            $I,
            $listUrl,
            [
                'filter' => [
                    'source' => PlaylistSources::Songs->value,
                    'type' => '',
                ],
            ],
            ['Alpha Songs Shuffle', 'Bravo Songs Hourly']
        );

        $this->seePlaylists(
            $I,
            $listUrl,
            ['searchPhrase' => 'Random'],
            ['Charlie Requests Random', 'Delta Remote Random']
        );

        $this->seePlaylists(
            $I,
            $listUrl,
            [
                'searchPhrase' => 'Random',
                'filter' => ['source' => PlaylistSources::Requests->value],
            ],
            ['Charlie Requests Random']
        );
    }

    /**
     * @before login
     */
    public function rejectInvalidPlaylistFilters(FunctionalTester $I): void
    {
        $I->wantTo('Reject playlist filters with values outside their enum.');

        $station = $this->getTestStation();
        $listUrl = '/api/station/' . $station->id . '/playlists';

        $this->seeFilterRejected($I, $listUrl, ['source' => 'bogus']);
        $this->seeFilterRejected($I, $listUrl, ['order' => 'bogus']);
        $this->seeFilterRejected($I, $listUrl, ['type' => PlaylistSources::Songs->value]);
        $this->seeFilterRejected(
            $I,
            $listUrl,
            ['source' => [PlaylistSources::Songs->value, 'bogus']]
        );
    }

    /**
     * @before login
     */
    public function savePreserveQueueOnRecursiveResetOfMembers(FunctionalTester $I): void
    {
        $I->wantTo('Save the recursive queue reset opt-out of playlist group members via API.');

        $station = $this->getTestStation();
        $listUrl = "/api/station/{$station->id}/playlists";

        $this->clearPlaylists($I, $listUrl);

        $songsId = Types::int($this->createPlaylist($I, $listUrl, [
            'name' => 'Songs Member',
            'source' => PlaylistSources::Songs->value,
        ])['id'] ?? null);

        $otherSongsId = Types::int($this->createPlaylist($I, $listUrl, [
            'name' => 'Other Songs Member',
            'source' => PlaylistSources::Songs->value,
        ])['id'] ?? null);

        $requestsId = Types::int($this->createPlaylist($I, $listUrl, [
            'name' => 'Requests Member',
            'source' => PlaylistSources::Requests->value,
        ])['id'] ?? null);

        $nestedGroupId = Types::int($this->createPlaylist($I, $listUrl, [
            'name' => 'Nested Group Member',
            'source' => PlaylistSources::Playlists->value,
        ])['id'] ?? null);

        $group = $this->createPlaylist($I, $listUrl, [
            'name' => 'Playlist Group',
            'source' => PlaylistSources::Playlists->value,
        ]);
        $groupLinks = Types::array($group['links'] ?? null);

        $I->haveHttpHeader('Content-Type', 'application/json');
        $I->sendPut(Types::string($groupLinks['members'] ?? null), [
            'members' => [
                [
                    'id' => $songsId,
                    'weight' => 1,
                    'preserve_queue_on_recursive_reset' => false,
                ],
                [
                    'id' => $otherSongsId,
                    'weight' => 2,
                    'preserve_queue_on_recursive_reset' => false,
                ],
                [
                    'id' => $songsId,
                    'weight' => 3,
                    'preserve_queue_on_recursive_reset' => true,
                ],
                [
                    'id' => $requestsId,
                    'weight' => 4,
                    'preserve_queue_on_recursive_reset' => true,
                ],
                [
                    'id' => $nestedGroupId,
                    'weight' => 5,
                    'preserve_queue_on_recursive_reset' => true,
                ],
            ],
        ]);
        $I->seeResponseCodeIs(200);

        $I->sendGet(Types::string($groupLinks['self'] ?? null));
        $I->seeResponseCodeIs(200);

        $body = Types::array(json_decode($I->grabResponse(), true, 512, JSON_THROW_ON_ERROR));

        $memberRows = [];
        foreach (Types::array($body['playlists'] ?? null) as $member) {
            $member = Types::array($member);

            $memberRows[] = [
                Types::int($member['id'] ?? null),
                $member['preserve_queue_on_recursive_reset'] ?? null,
            ];
        }

        $I->assertSame(
            [
                [$songsId, true],
                [$otherSongsId, false],
                [$songsId, true],
                [$requestsId, false],
                [$nestedGroupId, true],
            ],
            $memberRows
        );
    }

    /**
     * @before login
     */
    public function flagParentGroupsThatAvoidDuplicates(FunctionalTester $I): void
    {
        $I->wantTo('Flag the parent groups of a playlist that force duplicate avoidance on it via API.');

        $station = $this->getTestStation();
        $listUrl = "/api/station/{$station->id}/playlists";

        $this->clearPlaylists($I, $listUrl);

        $songs = $this->createPlaylist($I, $listUrl, [
            'name' => 'Greetings',
            'source' => PlaylistSources::Songs->value,
            'avoid_duplicates' => false,
        ]);

        $innerGroup = $this->createPlaylist($I, $listUrl, [
            'name' => 'Inner Group',
            'source' => PlaylistSources::Playlists->value,
            'avoid_duplicates' => false,
        ]);

        $middleGroup = $this->createPlaylist($I, $listUrl, [
            'name' => 'Middle Group',
            'source' => PlaylistSources::Playlists->value,
            'avoid_duplicates' => true,
        ]);

        $topGroupAvoiding = $this->createPlaylist($I, $listUrl, [
            'name' => 'Top Group Avoiding Duplicates',
            'source' => PlaylistSources::Playlists->value,
            'avoid_duplicates' => true,
        ]);

        $topGroupAllowing = $this->createPlaylist($I, $listUrl, [
            'name' => 'Top Group Allowing Duplicates',
            'source' => PlaylistSources::Playlists->value,
            'avoid_duplicates' => false,
        ]);

        $this->putMembers($I, $innerGroup, [$songs]);
        $this->putMembers($I, $middleGroup, [$innerGroup]);
        $this->putMembers($I, $topGroupAvoiding, [$middleGroup]);
        $this->putMembers($I, $topGroupAllowing, [$middleGroup]);

        // Inner Group has the setting disabled, but Middle Group above it enables it
        $I->assertSame(
            ['Inner Group' => true],
            $this->grabParentGroupsAvoidingDuplicates($I, $songs)
        );
        $I->assertSame(
            ['Middle Group' => true],
            $this->grabParentGroupsAvoidingDuplicates($I, $innerGroup)
        );
        $I->assertSame(
            [
                'Top Group Allowing Duplicates' => false,
                'Top Group Avoiding Duplicates' => true,
            ],
            $this->grabParentGroupsAvoidingDuplicates($I, $middleGroup)
        );
        $I->assertSame([], $this->grabParentGroupsAvoidingDuplicates($I, $topGroupAvoiding));
    }

    /**
     * @before login
     */
    public function savePlayOnlyViaGroupsOfScheduleItems(FunctionalTester $I): void
    {
        $I->wantTo('Save the play only via playlist groups option of schedule items via API.');

        $station = $this->getTestStation();
        $listUrl = "/api/station/{$station->id}/playlists";

        $this->clearPlaylists($I, $listUrl);

        $playlist = $this->createPlaylist(
            $I,
            $listUrl,
            [
                'name' => 'Member Songs',
                'source' => PlaylistSources::Songs->value,
                'schedule_items' => [
                    $this->scheduleItem(900, 1000, true),
                    $this->scheduleItem(1400, 1500, false),
                ],
            ],
            ['name' => 'Member Songs']
        );
        $links = Types::array($playlist['links'] ?? null);

        $I->sendGet(Types::string($links['self'] ?? null));
        $I->seeResponseCodeIs(200);

        $body = Types::array(json_decode($I->grabResponse(), true, 512, JSON_THROW_ON_ERROR));

        $playOnlyViaGroupsByStartTime = [];
        foreach (Types::array($body['schedule_items'] ?? null) as $scheduleItem) {
            $scheduleItem = Types::array($scheduleItem);
            $playOnlyViaGroupsByStartTime[Types::int($scheduleItem['start_time'] ?? null)] =
                $scheduleItem['play_only_via_groups'] ?? null;
        }
        ksort($playOnlyViaGroupsByStartTime);

        $I->assertSame([900 => true, 1400 => false], $playOnlyViaGroupsByStartTime);
    }

    /**
     * @before login
     */
    public function hidePlayOnlyViaGroupsItemsOfMembersFromSchedule(FunctionalTester $I): void
    {
        $I->wantTo('Hide schedule items of playlist group members that only play via their groups via API.');

        $station = $this->getTestStation();
        $listUrl = "/api/station/{$station->id}/playlists";

        $this->clearPlaylists($I, $listUrl);

        $member = $this->createPlaylist(
            $I,
            $listUrl,
            [
                'name' => 'Member Songs',
                'source' => PlaylistSources::Songs->value,
                'schedule_items' => [
                    $this->scheduleItem(900, 1000, true),
                    $this->scheduleItem(1400, 1500, false),
                ],
            ],
            ['name' => 'Member Songs']
        );

        $lone = $this->createPlaylist(
            $I,
            $listUrl,
            [
                'name' => 'Lone Songs',
                'source' => PlaylistSources::Songs->value,
                'schedule_items' => [
                    $this->scheduleItem(900, 1000, true),
                ],
            ],
            ['name' => 'Lone Songs']
        );

        $group = $this->createPlaylist($I, $listUrl, [
            'name' => 'Playlist Group',
            'source' => PlaylistSources::Playlists->value,
        ]);

        $this->putMembers($I, $group, [$member]);

        $expectedEventRows = [
            [Types::string($lone['name'] ?? null), '09:00'],
            [Types::string($member['name'] ?? null), '14:00'],
        ];

        $I->assertSame(
            $expectedEventRows,
            $this->grabScheduleEventRows($I, "{$listUrl}/schedule", 'title')
        );
        $I->assertSame(
            $expectedEventRows,
            $this->grabScheduleEventRows($I, "/api/station/{$station->id}/schedule", 'name')
        );
    }

    /**
     * @param array<array-key, mixed> $group
     * @param list<array<array-key, mixed>> $members
     */
    private function putMembers(FunctionalTester $I, array $group, array $members): void
    {
        $memberRows = [];
        foreach ($members as $index => $member) {
            $memberRows[] = [
                'id' => Types::int($member['id'] ?? null),
                'weight' => $index + 1,
            ];
        }

        $groupLinks = Types::array($group['links'] ?? null);

        $I->haveHttpHeader('Content-Type', 'application/json');
        $I->sendPut(Types::string($groupLinks['members'] ?? null), ['members' => $memberRows]);
        $I->seeResponseCodeIs(200);
    }

    /**
     * @param array<array-key, mixed> $playlist
     *
     * @return array<string, bool> Whether each parent group avoids duplicates, keyed and sorted by group name
     */
    private function grabParentGroupsAvoidingDuplicates(FunctionalTester $I, array $playlist): array
    {
        $links = Types::array($playlist['links'] ?? null);

        $I->sendGet(Types::string($links['self'] ?? null));
        $I->seeResponseCodeIs(200);

        $body = Types::array(json_decode($I->grabResponse(), true, 512, JSON_THROW_ON_ERROR));

        $avoidsDuplicatesByName = [];
        foreach (Types::array($body['playlist_groups'] ?? null) as $parentGroup) {
            $parentGroup = Types::array($parentGroup);
            $avoidsDuplicatesByName[Types::string($parentGroup['name'] ?? null)] =
                Types::bool($parentGroup['avoids_duplicates'] ?? null);
        }
        ksort($avoidsDuplicatesByName);

        return $avoidsDuplicatesByName;
    }

    /**
     * @param array<string, mixed> $json
     * @param array<string, mixed>|null $expectedJson
     * @return array<array-key, mixed>
     */
    private function createPlaylist(
        FunctionalTester $I,
        string $listUrl,
        array $json,
        ?array $expectedJson = null
    ): array {
        $I->haveHttpHeader('Content-Type', 'application/json');
        $I->sendPost($listUrl, $json);
        $I->seeResponseCodeIs(200);
        $I->seeResponseContainsJson($expectedJson ?? $json);

        return Types::array(json_decode($I->grabResponse(), true, 512, JSON_THROW_ON_ERROR));
    }

    /**
     * @param array<string, mixed> $params
     * @param list<string> $expectedNames
     */
    private function seePlaylists(
        FunctionalTester $I,
        string $listUrl,
        array $params,
        array $expectedNames
    ): void {
        ['total' => $total, 'names' => $names] = $this->fetchList($I, $listUrl, $params);

        sort($expectedNames);

        $I->assertSame($expectedNames, $names);
        $I->assertSame(count($expectedNames), $total);
    }

    /**
     * @param array<string, mixed> $filter
     */
    private function seeFilterRejected(FunctionalTester $I, string $listUrl, array $filter): void
    {
        $I->sendGet($listUrl, ['rowCount' => -1, 'filter' => $filter]);

        $I->seeResponseCodeIs(400);
        $I->seeResponseContainsJson([
            'code' => 400,
            'success' => false,
        ]);
    }

    /**
     * @param array<string, mixed> $params
     * @return array{total: int, names: list<string>}
     */
    private function fetchList(FunctionalTester $I, string $listUrl, array $params): array
    {
        $I->sendGet($listUrl, array_merge(['rowCount' => -1], $params));
        $I->seeResponseCodeIs(200);

        $body = Types::array(json_decode($I->grabResponse(), true, 512, JSON_THROW_ON_ERROR));

        $names = [];
        foreach (Types::array($body['rows'] ?? null) as $row) {
            $names[] = Types::string(Types::array($row)['name'] ?? null);
        }

        sort($names);

        return [
            'total' => Types::int($body['total'] ?? null),
            'names' => $names,
        ];
    }

    private function clearPlaylists(FunctionalTester $I, string $listUrl): void
    {
        $I->sendGet($listUrl, ['rowCount' => -1]);
        $I->seeResponseCodeIs(200);

        $body = Types::array(json_decode($I->grabResponse(), true, 512, JSON_THROW_ON_ERROR));

        foreach (Types::array($body['rows'] ?? null) as $row) {
            $links = Types::array(Types::array($row)['links'] ?? null);

            $I->sendDelete(Types::string($links['self'] ?? null));
            $I->seeResponseCodeIs(200);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function scheduleItem(int $startTime, int $endTime, bool $playOnlyViaGroups): array
    {
        return [
            'start_time' => $startTime,
            'end_time' => $endTime,
            'start_date' => null,
            'end_date' => null,
            'days' => [],
            'play_only_via_groups' => $playOnlyViaGroups,
        ];
    }

    /**
     * @return list<array{string, string}> Event name and start time (HH:MM), sorted by name
     */
    private function grabScheduleEventRows(FunctionalTester $I, string $scheduleUrl, string $nameKey): array
    {
        $I->sendGet($scheduleUrl, ['start' => '2030-01-14', 'end' => '2030-01-14']);
        $I->seeResponseCodeIs(200);

        $eventRows = [];
        foreach (Types::array(json_decode($I->grabResponse(), true, 512, JSON_THROW_ON_ERROR)) as $event) {
            $event = Types::array($event);
            $eventRows[] = [
                Types::string($event[$nameKey] ?? null),
                substr(Types::string($event['start'] ?? null), 11, 5),
            ];
        }
        sort($eventRows);

        return $eventRows;
    }
}
