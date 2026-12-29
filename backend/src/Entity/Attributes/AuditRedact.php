<?php

declare(strict_types=1);

namespace App\Entity\Attributes;

use Attribute;

/**
 * Include an item in the audit log to show it changed, but obscure
 * its value from the user (for secrets, API keys and such).
 */
#[Attribute(Attribute::TARGET_PROPERTY)]
final class AuditRedact
{
}
