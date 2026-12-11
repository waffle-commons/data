<?php

declare(strict_types=1);

namespace WaffleTests\Commons\Data\Fixture;

use Waffle\Commons\Contracts\Data\Mapper\DataMapperInterface;

/**
 * A {@see PersonRow} mapper whose identity is a path-traversal string, used to
 * prove the Firestore repository validates a document id with the same segment
 * rule as its collection path before any client call (S-A01-04).
 *
 * @implements DataMapperInterface<PersonRow>
 */
final class TraversalIdPersonMapper implements DataMapperInterface
{
    public const string HOSTILE_ID = '../../users/victim/people/7';

    #[\Override]
    public function target(): string
    {
        return 'people';
    }

    #[\Override]
    public function identityField(): string
    {
        return 'id';
    }

    #[\Override]
    public function fields(): array
    {
        return ['id', 'name', 'score'];
    }

    #[\Override]
    public function identify(object $entity): int|string|null
    {
        return self::HOSTILE_ID;
    }

    #[\Override]
    public function toRow(object $entity): array
    {
        return ['id' => $entity->id, 'name' => $entity->name, 'score' => $entity->score];
    }
}
