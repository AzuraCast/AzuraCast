<?php

declare(strict_types=1);

namespace App\Exception;

use App\Exception;
use Monolog\Level;
use Throwable;

final class RemoteUrlUnavailableException extends Exception
{
    public function __construct(
        string $message = 'The remote URL is unavailable.',
        int $code = 0,
        ?Throwable $previous = null,
        Level $loggerLevel = Level::Warning
    ) {
        parent::__construct($message, $code, $previous, $loggerLevel);
    }
}
