<?php

declare(strict_types=1);

namespace App\Radio\AutoDJ\RemoteUrl;

use Alchemy\BinaryDriver\Exception\ExecutionFailureException;
use App\Exception\RemoteUrlUnavailableException;
use App\Utilities\Types;
use Composer\CaBundle\CaBundle;
use FFMpeg\Driver\FFProbeDriver;
use FFMpeg\FFProbe;
use JsonException;

/**
 * Checks that a remote URL returns decodable audio before Liquidsoap gets it.
 * The network options mirror the pointer file of the `remote:` protocol in azuracast.liq.
 */
final readonly class RemoteStreamProbe
{
    private const int TIMEOUT_SECONDS = 6;

    private FFProbeDriver $ffprobeDriver;

    public function __construct()
    {
        // FFProbe::streams() takes no options & caches results, so we need to use the driver directly
        $this->ffprobeDriver = FFProbe::create(['timeout' => self::TIMEOUT_SECONDS])->getFFProbeDriver();
    }

    /**
     * @throws RemoteUrlUnavailableException
     */
    public function assertPlayable(string $finalUrl): void
    {
        try {
            $output = $this->ffprobeDriver->command($this->getProbeArguments($finalUrl));
        } catch (ExecutionFailureException $exception) {
            $errorOutput = trim(Types::string($exception->getErrorOutput()));

            throw new RemoteUrlUnavailableException(
                message: "ffprobe could not open the remote URL \"{$finalUrl}\": {$errorOutput}",
                previous: $exception
            );
        }

        if (!$this->hasAudioStream($output)) {
            throw new RemoteUrlUnavailableException("The remote URL \"{$finalUrl}\" has no audio stream.");
        }
    }

    /**
     * @return list<string>
     */
    private function getProbeArguments(string $finalUrl): array
    {
        return [
            '-v',
            'error',
            '-rw_timeout',
            '3000000',
            '-timeout',
            '3000000',
            '-max_redirects',
            '0',
            '-auth_type',
            'basic',
            '-protocol_whitelist',
            'http,https,tcp,tls,crypto',
            '-tls_verify',
            '1',
            '-ca_file',
            CaBundle::getSystemCaRootBundlePath(),
            '-probesize',
            '8192',
            '-analyzeduration',
            '100000',
            '-show_streams',
            '-select_streams',
            'a',
            '-of',
            'json',
            $finalUrl,
        ];
    }

    private function hasAudioStream(string $output): bool
    {
        try {
            $probeResult = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return false;
        }

        $streams = Types::array(Types::array($probeResult)['streams'] ?? []);

        return array_any(
            $streams,
            static fn(mixed $stream): bool => (Types::array($stream)['codec_type'] ?? null) === 'audio'
        );
    }
}
