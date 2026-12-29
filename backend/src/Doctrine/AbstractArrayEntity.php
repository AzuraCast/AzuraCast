<?php

declare(strict_types=1);

namespace App\Doctrine;

use App\Entity\Attributes\AuditCustomize;
use App\Entity\Attributes\AuditIgnore;
use App\Entity\Attributes\AuditRedact;
use JsonSerializable;
use ReflectionClass;
use ReflectionProperty;
use Symfony\Component\Serializer\Exception\NotNormalizableValueException;
use Symfony\Component\Serializer\Normalizer\DenormalizableInterface;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;

/**
 * @phpstan-consistent-constructor
 * @phpstan-type ConfigData array<string, mixed>
 */
abstract class AbstractArrayEntity implements JsonSerializable, DenormalizableInterface
{
    /** @var ConfigData */
    protected array $extraData = [];

    /**
     * @param ConfigData $data
     */
    public function __construct(
        array $data = []
    ) {
        $this->fromArray($data);
    }

    public function denormalize(
        DenormalizerInterface $denormalizer,
        array|string|int|float|bool $data,
        ?string $format = null,
        array $context = []
    ): void {
        // Disabled so that DoctrineEntityNormalizer falls back to setting an array for these values.
        throw new NotNormalizableValueException('Cannot denormalize into ArrayEntities.');
    }

    /**
     * @param AbstractArrayEntity|ConfigData|array<array-key, mixed> $data
     * @return $this
     */
    public function fromArray(
        array|self $data
    ): static {
        if ($data instanceof self) {
            $data = $data->toArray(true) ?? [];
        }

        // Only accept hashmap-style data, not lists.
        if (0 === count($data) || array_is_list($data)) {
            return $this;
        }

        foreach ($data as $dataKey => $dataVal) {
            if (!is_string($dataKey)) {
                continue;
            }

            // Don't set "empty" keys.
            $dataKey = trim($dataKey);
            if (empty($dataKey)) {
                continue;
            }

            if (property_exists($this, $dataKey)) {
                $this->$dataKey = $dataVal;
            } else {
                $this->extraData[$dataKey] = $dataVal;
            }
        }

        return $this;
    }

    /**
     * @return ConfigData|null
     */
    public function toArray(bool $rawValue = false): ?array
    {
        $return = ($rawValue) ? $this->extraData : [];
        $reflClass = new ReflectionClass(static::class);

        foreach ($reflClass->getProperties(ReflectionProperty::IS_PUBLIC) as $reflProp) {
            if (!$reflProp->isInitialized($this)) {
                continue;
            }

            $return[$reflProp->getName()] = $rawValue
                ? $reflProp->getRawValue($this)
                : $reflProp->getValue($this);
        }

        ksort($return);

        return (0 === count($return)) ? null : $return;
    }

    public function jsonSerialize(): array|object
    {
        $result = $this->toArray();
        return $result ?? (object)[];
    }

    /**
     * @return string[] Valid property names.
     */
    public static function getFields(): array
    {
        $reflClass = new ReflectionClass(static::class);
        return array_map(
            fn(ReflectionProperty $reflProp) => $reflProp->getName(),
            $reflClass->getProperties(ReflectionProperty::IS_PUBLIC)
        );
    }

    /**
     * @param ConfigData|null $sourceData
     * @param ConfigData|AbstractArrayEntity|null $newData
     * @return ConfigData|null
     */
    public static function merge(
        ?array $sourceData,
        array|self|null $newData
    ): array|null {
        $arrayEntity = new static((array)$sourceData);
        if ($newData !== null) {
            $arrayEntity->fromArray($newData);
        }

        return $arrayEntity->toArray(true);
    }

    /**
     * Filter sub-values to respect auditlog attributes.
     *
     * @param mixed $rawValue
     * @return mixed
     */
    public static function auditLog(
        mixed $rawValue
    ): mixed {
        if (!is_array($rawValue)) {
            return $rawValue;
        }

        $reflClass = new ReflectionClass(static::class);

        $newValue = [];
        foreach ($rawValue as $key => $value) {
            if ($reflClass->hasProperty($key)) {
                $reflProp = $reflClass->getProperty($key);

                $ignoreAttr = $reflProp->getAttributes(AuditIgnore::class);
                if (!empty($ignoreAttr)) {
                    continue;
                }

                $redactAttr = $reflProp->getAttributes(AuditRedact::class);
                if (!empty($redactAttr)) {
                    $newValue[$key] = '(REDACTED)';
                    continue;
                }

                // If the property specifies a custom audit formatter, use it.
                $customizeAttr = $reflProp->getAttributes(AuditCustomize::class);
                if (!empty($customizeAttr)) {
                    $customizeAttr = $customizeAttr[0];
                    /** @var AuditCustomize $customizeObj */
                    $customizeObj = $customizeAttr->newInstance();

                    $newValue[$key] = $customizeObj->getValue($value);
                    continue;
                }
            }

            $newValue[$key] = $value;
        }

        return $newValue;
    }
}
