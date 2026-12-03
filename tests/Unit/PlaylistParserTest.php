<?php

declare(strict_types=1);

namespace Unit;

use App\Radio\PlaylistFileEntry;
use App\Radio\PlaylistParser;
use Codeception\Test\Unit;

final class PlaylistParserTest extends Unit
{
    public function testM3uEntriesKeepTheirExtinfLength(): void
    {
        $playlist = <<<'M3U'
            #EXTM3U
            #EXTINF:123.5,Alpha - One
            http://example.com/one.mp3

            #EXTINF:-1 tvg-id="live",Live
            #EXTGRP:News
            http://example.com/live
            relative/two.mp3
            M3U;

        self::assertEquals(
            [
                new PlaylistFileEntry('http://example.com/one.mp3', 123.5),
                new PlaylistFileEntry('http://example.com/live'),
                new PlaylistFileEntry('relative/two.mp3'),
            ],
            PlaylistParser::getEntries("\xEF\xBB\xBF" . str_replace("\n", "\r\n", $playlist))
        );
    }

    public function testPlsEntriesAreOrderedByNumberWithTheirLength(): void
    {
        $playlist = <<<'PLS'
            [playlist]
            NumberOfEntries=4
            File2=http://example.com/two
            Length2=-1
            File1=http://example.com/one
            Title1=One
            Length1=200
            File3=http://example.com/three
            File4=
            Version=2
            PLS;

        self::assertEquals(
            [
                new PlaylistFileEntry('http://example.com/one', 200.0),
                new PlaylistFileEntry('http://example.com/two'),
                new PlaylistFileEntry('http://example.com/three'),
            ],
            PlaylistParser::getEntries($playlist)
        );
    }

    public function testSongsAreTheEntryPaths(): void
    {
        self::assertSame(
            ['http://example.com/one.mp3', 'two.mp3'],
            PlaylistParser::getSongs("#EXTINF:10,One\nhttp://example.com/one.mp3\ntwo.mp3\n")
        );
    }
}
