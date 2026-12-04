<?php

declare(strict_types=1);

namespace Functional;

use App\Entity\Enums\PlaylistOrders;
use App\Entity\Enums\PlaylistRemoteTypes;
use App\Entity\Enums\PlaylistSources;
use App\Entity\Enums\PlaylistTypes;
use App\Entity\StationPlaylist;
use App\Exception\RemoteUrlUnavailableException;
use App\Radio\AutoDJ\RemoteUrl\RemotePlaylistEntryProvider;
use App\Tests\AutoDJ\FakeRemoteUrlResolver;
use App\Utilities\Types;
use DI\Container;
use FunctionalTester;
use LogicException;

class Api_Stations_PlaylistsCest extends CestAbstract
{
    /**
     * @before setupComplete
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
     * @before setupComplete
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
                'remote_url' => 'https://remote-url.example.com/stream.mp3',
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
     * @before setupComplete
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
     * @before setupComplete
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
     * @before setupComplete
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
     * @before setupComplete
     * @before login
     */
    public function manageRemoteUrlPlaylists(FunctionalTester $I): void
    {
        $I->wantTo('Save remote URL playlists with their rotation type and play length via API.');

        $station = $this->getTestStation();
        $listUrl = "/api/station/{$station->id}/playlists";

        $this->clearPlaylists($I, $listUrl);

        $remote = $this->createPlaylist($I, $listUrl, [
            'name' => 'Remote News',
            'source' => PlaylistSources::RemoteUrl->value,
            'type' => PlaylistTypes::OncePerXSongs->value,
            'play_per_songs' => 4,
            'remote_url' => 'https://remote-url.example.com/news.mp3',
            'remote_type' => PlaylistRemoteTypes::Stream->value,
            'remote_play_minutes' => 30,
        ]);
        $remoteSelfLink = Types::string(Types::array($remote['links'] ?? null)['self'] ?? null);

        $I->haveHttpHeader('Content-Type', 'application/json');
        $I->sendPut($remoteSelfLink, [
            'remote_play_minutes' => 90,
        ]);
        $I->seeResponseCodeIs(200);

        $I->sendGet($remoteSelfLink);
        $I->seeResponseContainsJson([
            'type' => PlaylistTypes::OncePerXSongs->value,
            'remote_play_minutes' => 90,
        ]);

        $this->createPlaylist(
            $I,
            $listUrl,
            [
                'name' => 'Remote Relay',
                'source' => PlaylistSources::RemoteUrl->value,
                'remote_url' => 'https://remote-url.example.com/relay.mp3',
            ],
            [
                'name' => 'Remote Relay',
                'type' => PlaylistTypes::Standard->value,
                'remote_play_minutes' => StationPlaylist::DEFAULT_REMOTE_PLAY_MINUTES,
            ]
        );

        $this->createPlaylist($I, $listUrl, [
            'name' => 'Remote Advanced',
            'source' => PlaylistSources::RemoteUrl->value,
            'type' => PlaylistTypes::Advanced->value,
            'remote_url' => 'https://remote-url.example.com/advanced.mp3',
        ]);
    }

    /**
     * @before setupComplete
     * @before login
     */
    public function rejectInvalidRemoteUrlPlaylists(FunctionalTester $I): void
    {
        $I->wantTo('Reject remote URL playlists without a valid URL or play length via API.');

        $station = $this->getTestStation();
        $listUrl = "/api/station/{$station->id}/playlists";

        $remoteJson = [
            'name' => 'Invalid Remote',
            'source' => PlaylistSources::RemoteUrl->value,
            'remote_url' => 'https://remote-url.example.com/stream.mp3',
        ];

        $this->seePlaylistRejected($I, $listUrl, [...$remoteJson, 'remote_url' => null]);
        $this->seePlaylistRejected(
            $I,
            $listUrl,
            [...$remoteJson, 'remote_url' => 'ftp://remote-url.example.com/stream.mp3']
        );
        $this->seePlaylistRejected($I, $listUrl, [...$remoteJson, 'remote_play_minutes' => 0]);
        $this->seePlaylistRejected($I, $listUrl, [...$remoteJson, 'remote_play_minutes' => 1441]);
    }

    /**
     * @before setupComplete
     * @before login
     */
    public function keepRemoteUrlPlaylistsOutOfGroups(FunctionalTester $I): void
    {
        $I->wantTo('Keep remote URL playlists out of playlist groups via API.');

        $station = $this->getTestStation();
        $listUrl = "/api/station/{$station->id}/playlists";

        $this->clearPlaylists($I, $listUrl);

        $remoteId = Types::int($this->createPlaylist($I, $listUrl, [
            'name' => 'Remote Member',
            'source' => PlaylistSources::RemoteUrl->value,
            'remote_url' => 'https://remote-url.example.com/stream.mp3',
        ])['id'] ?? null);

        $songs = $this->createPlaylist($I, $listUrl, [
            'name' => 'Songs Member',
            'source' => PlaylistSources::Songs->value,
        ]);

        $group = $this->createPlaylist($I, $listUrl, [
            'name' => 'Playlist Group',
            'source' => PlaylistSources::Playlists->value,
        ]);
        $membersUrl = Types::string(Types::array($group['links'] ?? null)['members'] ?? null);

        $I->haveHttpHeader('Content-Type', 'application/json');
        $I->sendPut($membersUrl, ['members' => [['id' => $remoteId]]]);
        $I->dontSeeResponseCodeIs(200);

        $I->sendPut($membersUrl, ['members' => [['id' => Types::int($songs['id'] ?? null)]]]);
        $I->seeResponseCodeIs(200);

        $I->sendPut(Types::string(Types::array($songs['links'] ?? null)['self'] ?? null), [
            'source' => PlaylistSources::RemoteUrl->value,
            'remote_url' => 'https://remote-url.example.com/stream.mp3',
        ]);
        $I->seeResponseCodeIs(400);
    }

    /**
     * @before setupComplete
     * @before login
     */
    public function reloadRemotePlaylists(FunctionalTester $I): void
    {
        $I->wantTo('Offer reloading only for remote URL playlists of the type "Playlist" via API.');

        $station = $this->getTestStation();
        $listUrl = "/api/station/{$station->id}/playlists";

        $remotePlaylist = $this->createPlaylist($I, $listUrl, [
            'name' => 'Remote M3U',
            'source' => PlaylistSources::RemoteUrl->value,
            'remote_url' => 'https://remote-url.example.com/list.m3u',
            'remote_type' => PlaylistRemoteTypes::Playlist->value,
        ]);
        $remoteStream = $this->createPlaylist($I, $listUrl, [
            'name' => 'Remote Stream',
            'source' => PlaylistSources::RemoteUrl->value,
            'remote_url' => 'https://remote-url.example.com/stream.mp3',
            'remote_type' => PlaylistRemoteTypes::Stream->value,
        ]);

        $I->assertArrayHasKey('reload', Types::array($remotePlaylist['links'] ?? null));
        $I->assertArrayNotHasKey('reload', Types::array($remoteStream['links'] ?? null));

        $remoteStreamId = Types::int($remoteStream['id'] ?? null);
        $I->sendPut("/api/station/{$station->id}/playlist/{$remoteStreamId}/reload");
        $I->seeResponseCodeIs(400);
    }

    /**
     * @before setupComplete
     */
    public function reloadRemotePlaylistEntries(FunctionalTester $I): void
    {
        $I->wantTo('Start a reloaded remote playlist over and keep its entries when the reload fails.');

        $playlist = new StationPlaylist($this->getTestStation());
        $playlist->name = 'Remote M3U';
        $playlist->source = PlaylistSources::RemoteUrl;
        $playlist->remote_type = PlaylistRemoteTypes::Playlist;
        $playlist->remote_url = 'https://remote-url.example.com/list.m3u';
        $this->em->persist($playlist);
        $this->em->flush();

        $entryProvider = $this->makeRemotePlaylistEntryProvider([
            'https://remote-url.example.com/list.m3u' => "#EXTM3U\none.mp3\ntwo.mp3\nthree.mp3",
        ]);

        $I->assertSame('https://remote-url.example.com/one.mp3', $entryProvider->consumeNextEntry($playlist)->url);
        $I->assertSame('https://remote-url.example.com/two.mp3', $entryProvider->consumeNextEntry($playlist)->url);

        $I->assertCount(3, $entryProvider->reload($playlist));
        $I->assertSame('https://remote-url.example.com/one.mp3', $entryProvider->consumeNextEntry($playlist)->url);

        $I->expectThrowable(
            RemoteUrlUnavailableException::class,
            fn() => $this->makeRemotePlaylistEntryProvider([])->reload($playlist)
        );
        $I->assertSame('https://remote-url.example.com/two.mp3', $entryProvider->consumeNextEntry($playlist)->url);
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
     * @param array<string, mixed> $json
     */
    private function seePlaylistRejected(FunctionalTester $I, string $listUrl, array $json): void
    {
        $I->haveHttpHeader('Content-Type', 'application/json');
        $I->sendPost($listUrl, $json);
        $I->seeResponseCodeIs(400);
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
     * @param array<string, string> $remoteBodies
     */
    private function makeRemotePlaylistEntryProvider(array $remoteBodies): RemotePlaylistEntryProvider
    {
        $container = $this->di;
        if (!$container instanceof Container) {
            throw new LogicException('The playlists cest needs the PHP-DI container.');
        }

        return $container->make(RemotePlaylistEntryProvider::class, [
            'remoteUrlResolver' => FakeRemoteUrlResolver::create($remoteBodies),
        ]);
    }
}
