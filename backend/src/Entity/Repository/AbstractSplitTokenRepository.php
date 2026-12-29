<?php

declare(strict_types=1);

namespace App\Entity\Repository;

use App\Doctrine\Repository;
use App\Entity\Interfaces\SplitTokenEntityInterface;
use App\Security\SplitToken;

/**
 * @template TEntity of SplitTokenEntityInterface
 * @extends Repository<TEntity>
 */
abstract class AbstractSplitTokenRepository extends Repository
{
    /**
     * Given an API key string in the format `identifier:verifier`, find and authenticate an API key.
     *
     * @param string $key
     * @return TEntity|null
     */
    public function authenticate(string $key): ?SplitTokenEntityInterface
    {
        $userSuppliedToken = SplitToken::fromKeyString($key);

        $tokenEntity = $this->getValidEntity($userSuppliedToken->identifier);

        return $tokenEntity === null || !$tokenEntity->verify($userSuppliedToken)
            ? null
            : $tokenEntity;
    }

    /**
     * @param string $identifier
     * @return TEntity|null
     */
    abstract public function getValidEntity(string $identifier): ?SplitTokenEntityInterface;
}
