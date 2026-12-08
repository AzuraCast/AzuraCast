<?php

declare(strict_types=1);

namespace App\Entity;

use App\Entity\Interfaces\IdentifiableEntityInterface;
use App\OpenApi;
use App\Utilities\Time;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use JsonSerializable;
use OpenApi\Attributes as OA;

#[
    OA\Schema(type: "object"),
    ORM\Entity,
    ORM\Table(name: 'relays'),
    ORM\HasLifecycleCallbacks
]
final class Relay implements IdentifiableEntityInterface, JsonSerializable
{
    use Traits\HasAutoIncrementId;
    use Traits\TruncateStrings;

    #[
        OA\Property(example: "https://custom-url.example.com"),
        ORM\Column(length: 255)
    ]
    public readonly string $base_url;

    #[ORM\ManyToOne(inversedBy: 'relays')]
    #[ORM\JoinColumn(name: 'user_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    public readonly User $creator;

    #[
        OA\Property(example: "Relay"),
        ORM\Column(length: 100, nullable: true)
    ]
    public ?string $name = 'Relay' {
        set => $this->truncateNullableString($value, 100);
    }

    #[
        OA\Property(example: true),
        ORM\Column
    ]
    public bool $is_visible_on_public_pages = true;

    #[
        OA\Property(
            type: 'string',
            format: 'date-time',
            example: OpenApi::SAMPLE_DATETIME
        ),
        ORM\Column(type: 'datetime_immutable', precision: 6)
    ]
    public readonly DateTimeImmutable $created_at;

    #[
        OA\Property(
            type: 'string',
            format: 'date-time',
            example: OpenApi::SAMPLE_DATETIME
        ),
        ORM\Column(type: 'datetime_immutable', precision: 6)
    ]
    public DateTimeImmutable $updated_at;

    /** @var Collection<int, StationRemote> */
    #[ORM\OneToMany(targetEntity: StationRemote::class, mappedBy: 'relay')]
    public private(set) Collection $remotes;

    public function __construct(
        string $baseUrl,
        User $creator
    ) {
        $this->base_url = $this->truncateString($baseUrl);
        $this->creator = $creator;

        $now = Time::nowUtc();
        $this->created_at = $now;
        $this->updated_at = $now;

        $this->remotes = new ArrayCollection();
    }

    #[ORM\PreUpdate]
    public function preUpdate(): void
    {
        $this->updated_at = Time::nowUtc();
    }

    public function __clone(): void
    {
        $this->remotes = new ArrayCollection();
    }

    public function jsonSerialize(): array
    {
        return [
            'base_url' => $this->base_url,
            'creator' => $this->creator,
            'name' => $this->name,
            'is_visible_on_public_pages' => $this->is_visible_on_public_pages,
            'created_at' => $this->created_at->format(DateTimeInterface::ATOM),
            'updated_at' => $this->updated_at->format(DateTimeInterface::ATOM),
        ];
    }
}
