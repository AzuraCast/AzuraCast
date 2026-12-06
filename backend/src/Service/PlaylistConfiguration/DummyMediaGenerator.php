<?php

declare(strict_types=1);

namespace App\Service\PlaylistConfiguration;

use App\Container\EntityManagerAwareTrait;
use App\Container\LoggerAwareTrait;
use App\Entity\StationMedia;
use App\Entity\StorageLocation;
use App\Media\MediaProcessor;
use App\Service\PlaylistConfiguration\Schema\MediaEntry;
use App\Utilities\File;
use FFMpeg\FFMpeg;
use Symfony\Component\Filesystem\Filesystem;

final class DummyMediaGenerator
{
    use LoggerAwareTrait;
    use EntityManagerAwareTrait;

    public const string DUMMY_ISRC_MARKER = 'DUMMY';

    private ?FFMpeg $ffmpeg = null;

    /**
     * Temp paths of files generated, keyed by "{extension}:{seconds}".
     *
     * @var array<string, string>
     */
    private array $renderedSilentFiles = [];

    public function __construct(
        private readonly MediaProcessor $mediaProcessor
    ) {
    }

    public function __destruct()
    {
        new Filesystem()->remove($this->renderedSilentFiles);
    }

    public function generate(StorageLocation $storageLocation, MediaEntry $identity): ?StationMedia
    {
        $path = $identity->path;
        $length = $identity->length;

        $tmpPath = $this->copySilentFile($length, $path);

        try {
            $media = $this->mediaProcessor->processAndUpload($storageLocation, $path, $tmpPath);
        } finally {
            if (is_file($tmpPath)) {
                @unlink($tmpPath);
            }
        }

        if ($media === null) {
            return null;
        }

        $media->artist = $identity->artist;
        $media->title = $identity->title;
        $media->album = $identity->album;
        $media->genre = $identity->genre;
        $media->isrc = self::DUMMY_ISRC_MARKER;
        $media->length = $length;
        $media->text = null;
        $media->updateMetaFields();

        $this->em->persist($media);
        $this->em->flush();

        return $media;
    }

    private function copySilentFile(float $length, string $targetPath): string
    {
        [$codec, $extension] = $this->getCodecAndExtension($targetPath);
        $seconds = max(1, (int) round($length));

        $renderedFile = $this->getRenderedSilentFile($codec, $extension, $seconds);

        $tmpPath = File::generateTempPath("dummy.{$extension}");
        new Filesystem()->copy($renderedFile, $tmpPath, true);

        return $tmpPath;
    }

    /**
     * @return array{string, string} Codec and file extension
     */
    private function getCodecAndExtension(string $targetPath): array
    {
        return match (strtolower(pathinfo($targetPath, PATHINFO_EXTENSION))) {
            'flac' => ['flac', 'flac'],
            'ogg' => ['libvorbis', 'ogg'],
            default => ['libmp3lame', 'mp3'],
        };
    }

    private function getRenderedSilentFile(string $codec, string $extension, int $seconds): string
    {
        return $this->renderedSilentFiles["{$extension}:{$seconds}"] ??= $this->renderSilentFile(
            $codec,
            $extension,
            $seconds
        );
    }

    private function renderSilentFile(string $codec, string $extension, int $seconds): string
    {
        $tmpPath = File::generateTempPath('dummy.' . $extension);
        @unlink($tmpPath); // Ffmpeg won't overwrite the empty file.

        $this->getFFMpeg()->getFFMpegDriver()->command([
            '-f',
            'lavfi',
            '-i',
            'anullsrc=r=44100:cl=stereo',
            '-t',
            (string) $seconds,
            '-q:a',
            '9',
            '-acodec',
            $codec,
            $tmpPath,
        ]);

        return $tmpPath;
    }

    private function getFFMpeg(): FFMpeg
    {
        return $this->ffmpeg ??= FFMpeg::create([], $this->logger);
    }
}
