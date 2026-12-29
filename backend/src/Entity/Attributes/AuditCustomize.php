<?php

declare(strict_types=1);

namespace App\Entity\Attributes;

use Attribute;

/**
 * Customize how an individual item is logged in the audit log.
 */
#[Attribute(Attribute::TARGET_PROPERTY)]
final class AuditCustomize
{
    /**
     * @param array{object|class-string, non-empty-string}&callable $customParser
     */
    public function __construct(
        private readonly array $customParser
    ) {
    }

    public function getValue(mixed $rawValue): mixed
    {
        return ($this->customParser)($rawValue);
    }
}
