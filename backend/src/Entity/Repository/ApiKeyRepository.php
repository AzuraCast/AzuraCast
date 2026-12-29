<?php

declare(strict_types=1);

namespace App\Entity\Repository;

use App\Entity\ApiKey;
use App\Entity\Interfaces\SplitTokenEntityInterface;

/**
 * @extends AbstractSplitTokenRepository<ApiKey>
 */
final class ApiKeyRepository extends AbstractSplitTokenRepository
{
    protected string $entityClass = ApiKey::class;

    public function getValidEntity(string $identifier): ?SplitTokenEntityInterface
    {
        $record = $this->repository->find($identifier);

        return ($record instanceof ApiKey)
            ? $record
            : null;
    }
}
