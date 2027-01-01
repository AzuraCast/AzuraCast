<?php

declare(strict_types=1);

namespace App\Entity;

use App\Doctrine\AbstractArrayEntity;
use App\Utilities\Time;

final class StationMediaComputedAutoCue extends AbstractArrayEntity
{
    private const string LIQUIDSOAP_START_NEXT = 'start_next';

    public int $mtime = 0;

    public int $computed_at = 0;

    /** @var array<string, float> */
    public array $values = [];

    /**
     * @param array<array-key, mixed> $computedValues
     */
    public static function fromComputedValues(int $mtime, array $computedValues): self
    {
        return new self([
            'mtime' => $mtime,
            'computed_at' => Time::nowUtc()->getTimestamp(),
            'values' => self::toStoredValues($computedValues),
        ]);
    }

    public function isValidFor(int $mtime, int $maxAgeDays): bool
    {
        return $this->isComputedFor($mtime) && !$this->isExpired($maxAgeDays);
    }

    public function isComputedFor(int $mtime): bool
    {
        return $this->mtime === $mtime;
    }

    /**
     * @param array<array-key, mixed> $computedValues
     *
     * @return array<string, float>
     */
    private static function toStoredValues(array $computedValues): array
    {
        $computedValues[StationMediaMetadata::CROSS_START_NEXT] ??= $computedValues[self::LIQUIDSOAP_START_NEXT] ?? null;

        return array_filter(
            new StationMediaMetadata($computedValues)->toArray() ?? [],
            fn(?float $value): bool => $value !== null
        );
    }

    private function isExpired(int $maxAgeDays): bool
    {
        if ($maxAgeDays === 0) {
            return false;
        }

        return $this->computed_at <= Time::nowUtc()->subDays($maxAgeDays)->getTimestamp();
    }
}
