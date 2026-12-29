<?php

declare(strict_types=1);

namespace Unit;

use App\Entity\Station;
use App\Radio\Backend\Liquidsoap\ConfigWriter;
use App\Sync\Task\CleanupStorageTask;
use App\Tests\Module;
use Codeception\Test\Unit;
use Symfony\Component\Filesystem\Filesystem;
use UnitTester;

final class CleanupStorageTaskTest extends Unit
{
    private const int OLD_FILE_AGE = 7200;
    private const int RECENT_FILE_AGE = 60;

    protected UnitTester $tester;

    private CleanupStorageTask $task;

    private Station $station;

    protected function _inject(Module $testsModule): void
    {
        $this->task = $testsModule->container->get(CleanupStorageTask::class);
    }

    protected function _before(): void
    {
        $this->station = new Station();
        $this->station->radio_base_dir = sys_get_temp_dir() . '/' . uniqid('hls_cleanup_', true);
        $this->station->enable_hls = true;

        mkdir($this->station->getRadioHlsDir(), recursive: true);
        mkdir($this->station->getRadioConfigDir());
    }

    protected function _after(): void
    {
        (new Filesystem())->remove($this->station->radio_base_dir);
    }

    public function testRemovesOldFilesOfRemovedStreamsAndEarlierRuns(): void
    {
        $this->writeHlsFile('live.m3u8', self::OLD_FILE_AGE);
        $this->writeHlsFile('aac_lofi.m3u8', self::RECENT_FILE_AGE);
        $this->writeHlsFile('aac_lofi_4_1797710000_42.ts', self::RECENT_FILE_AGE);
        $this->writeHlsFile('aac_lofi_4_1797700000_7.ts', self::OLD_FILE_AGE);
        $this->writeHlsFile('aac_renamed.m3u8', self::OLD_FILE_AGE);
        $this->writeHlsFile('aac_renamed_4_1797700000_7.ts', self::OLD_FILE_AGE);

        $this->task->cleanStationHlsFiles($this->station);

        self::assertSame(
            ['aac_lofi.m3u8', 'aac_lofi_4_1797710000_42.ts', 'live.m3u8'],
            $this->listHlsFiles()
        );
    }

    public function testKeepsFilesWithinTheSegmentWindowOfLongSegments(): void
    {
        $backendConfig = $this->station->backend_config;
        $backendConfig->hls_segment_length = 600;
        $backendConfig->hls_segments_in_playlist = 5;
        $backendConfig->hls_segments_overhead = 2;
        $this->station->backend_config = $backendConfig;

        $this->writeHlsFile('aac_lofi_600_1797700000_7.ts', 7000);
        $this->writeHlsFile('aac_lofi_600_1797690000_1.ts', 8000);

        $this->task->cleanStationHlsFiles($this->station);

        self::assertSame(['aac_lofi_600_1797700000_7.ts'], $this->listHlsFiles());
    }

    public function testKeepsSegmentsOfTheSavedState(): void
    {
        $this->writeHlsFile('live.m3u8', self::OLD_FILE_AGE);
        $this->writeHlsFile('aac_lofi.m3u8', self::OLD_FILE_AGE);
        $this->writeHlsFile('aac_lofi_4_1797700000_6.ts', self::OLD_FILE_AGE);
        $this->writeHlsFile('aac_lofi_4_1797700004_7.ts', self::OLD_FILE_AGE);
        $this->writeHlsFile('aac_lofi_4_1797600000_1.ts', self::OLD_FILE_AGE);
        $this->writeHlsState(self::OLD_FILE_AGE, 'aac_lofi_4_1797700000_6.ts', 'aac_lofi_4_1797700004_7.ts');

        $this->task->cleanStationHlsFiles($this->station);

        self::assertSame(
            ['aac_lofi_4_1797700000_6.ts', 'aac_lofi_4_1797700004_7.ts', 'live.m3u8'],
            $this->listHlsFiles()
        );
    }

    public function testIgnoresSavedStateOlderThanTheHlsFiles(): void
    {
        $this->writeHlsFile('live.m3u8', self::RECENT_FILE_AGE);
        $this->writeHlsFile('aac_lofi_4_1797710000_1.ts', self::RECENT_FILE_AGE);
        $this->writeHlsFile('aac_lofi_4_1797700000_7.ts', self::OLD_FILE_AGE);
        $this->writeHlsState(self::OLD_FILE_AGE, 'aac_lofi_4_1797700000_7.ts');

        $this->task->cleanStationHlsFiles($this->station);

        self::assertSame(['aac_lofi_4_1797710000_1.ts', 'live.m3u8'], $this->listHlsFiles());
    }

    public function testRemovesOldFilesWhenHlsIsDisabled(): void
    {
        $this->station->enable_hls = false;

        $this->writeHlsFile('live.m3u8', self::OLD_FILE_AGE);
        $this->writeHlsFile('aac_lofi_4_1797700000_7.ts', self::OLD_FILE_AGE);
        $this->writeHlsFile('aac_lofi_4_1797710000_42.ts', self::RECENT_FILE_AGE);
        $this->writeHlsState(self::OLD_FILE_AGE, 'aac_lofi_4_1797700000_7.ts');

        $this->task->cleanStationHlsFiles($this->station);

        self::assertSame(['aac_lofi_4_1797710000_42.ts'], $this->listHlsFiles());
    }

    private function writeHlsFile(string $filename, int $age): void
    {
        touch($this->station->getRadioHlsDir() . '/' . $filename, time() - $age);
    }

    private function writeHlsState(int $age, string ...$segmentFilenames): void
    {
        $segments = [];
        foreach ($segmentFilenames as $id => $filename) {
            $segments[] = [
                'id' => $id,
                'discontinuous' => false,
                'current_discontinuity' => 0,
                'filename' => $this->station->getRadioHlsDir() . '/' . $filename,
                'extra_tags' => [],
                'len' => 176400,
                'carried_len' => 0,
            ];
        }

        $stateFile = ConfigWriter::getHlsStateFile($this->station);

        file_put_contents($stateFile, json_encode([
            'streams' => [
                [
                    'name' => 'aac_lofi',
                    'position' => count($segments),
                    'pending_extra_tags' => [],
                    'discontinuity_count' => 0,
                ],
            ],
            'segments' => ['aac_lofi' => $segments],
        ], JSON_THROW_ON_ERROR));

        touch($stateFile, time() - $age);
    }

    /**
     * @return string[]
     */
    private function listHlsFiles(): array
    {
        return array_values(
            array_diff(
                scandir($this->station->getRadioHlsDir()) ?: [],
                ['.', '..']
            )
        );
    }
}
