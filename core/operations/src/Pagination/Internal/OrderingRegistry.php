<?php

declare(strict_types=1);

namespace Flex\Operations\Pagination\Internal;

use Flex\Foundation\Data\Laravel\JsonDocuments;
use Flex\Operations\Definition\Data\Operation;
use Flex\Operations\Validation\Laravel\JsonCanonical;
use InvalidArgumentException;
use Packman\Attributes\Internal;

/** Immutable field, direction and type projection. The last key is the unique tie-breaker. */
#[Internal]
final readonly class OrderingRegistry implements \Flex\Operations\Pagination\Contracts\OrderingRegistry
{
    /**
     * @param  array<string, array{direction: string, fields: list<string>, types: list<string>}>  $orderings
     */
    private function __construct(private array $orderings) {}

    /** @param list<Operation> $operations */
    public static function fromOperations(array $operations): self
    {
        $orderings = [];

        foreach ($operations as $operation) {
            $pagination = JsonDocuments::optionalMap($operation->pagination);
            if ($pagination === null) {
                continue;
            }

            [$ordering, $descriptor] = self::descriptor($operation->id, $pagination);
            $existing = $orderings[$ordering] ?? null;

            if ($existing !== null && $existing !== $descriptor) {
                throw new InvalidArgumentException('Ordering version ['.$ordering.'] conflicts.');
            }

            $orderings[$ordering] = $descriptor;
        }

        ksort($orderings);

        return new self($orderings);
    }

    /** @param array<string, mixed> $pagination */
    public static function fromPagination(string $operationId, array $pagination): self
    {
        [$ordering, $descriptor] = self::descriptor($operationId, $pagination);

        return new self([$ordering => $descriptor]);
    }

    /**
     * @return array{direction: string, fields: list<string>, types: list<string>}|null
     */
    public function find(string $ordering): ?array
    {
        return $this->orderings[$ordering] ?? null;
    }

    public function canonicalBytes(): string
    {
        return JsonCanonical::encode($this->orderings);
    }

    /**
     * @param  array<string, mixed>  $pagination
     * @return array{string, array{direction: string, fields: list<string>, types: list<string>}}
     */
    private static function descriptor(string $operationId, array $pagination): array
    {
        $ordering = $pagination['ordering'] ?? null;
        $direction = $pagination['direction'] ?? null;
        $fields = $pagination['fields'] ?? null;
        $types = $pagination['types'] ?? null;
        $unique = $pagination['unique'] ?? null;

        if (! is_string($ordering) || $ordering === ''
            || ! in_array($direction, ['asc', 'desc'], true)
            || ! is_array($fields) || ! array_is_list($fields) || $fields === []
            || ! is_array($types) || ! array_is_list($types)
            || count($fields) !== count($types)
            || ! is_string($unique) || $unique === '' || $unique !== array_last($fields)) {
            throw new InvalidArgumentException('Operation ['.$operationId.'] ordering must end with a unique tie-breaker.');
        }

        $normalizedFields = [];
        $normalizedTypes = [];

        foreach ($fields as $index => $field) {
            $type = $types[$index];

            if (! is_string($field) || $field === '' || in_array($field, $normalizedFields, true)
                || ! in_array($type, ['string', 'int', 'float', 'bool'], true)) {
                throw new InvalidArgumentException('Operation ['.$operationId.'] ordering fields are invalid.');
            }

            $normalizedFields[] = $field;
            $normalizedTypes[] = $type;
        }

        return [$ordering, [
            'direction' => $direction,
            'fields' => $normalizedFields,
            'types' => $normalizedTypes,
        ]];
    }
}
