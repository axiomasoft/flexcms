<?php

declare(strict_types=1);

namespace Flex\Search\Query\Data;

use Flex\Foundation\Data\Data\EntityHandle;
use Flex\Foundation\Data\Data\FieldSelection;
use Flex\Search\Projection\Data\ProjectionInput;
use InvalidArgumentException;
use Packman\Attributes\Api;

#[Api(since: '2.0.0')]
final readonly class SearchQuery
{
    /**
     * @param  list<string>  $searchFields
     * @param  list<SearchFilter>  $filters
     * @param  list<SearchSort>  $sort
     * @param  list<string>  $fields
     * @param  list<string>  $facets
     */
    public function __construct(
        public EntityHandle $entity,
        public ?string $text = null,
        public array $searchFields = [],
        public array $filters = [],
        public array $sort = [],
        public array $fields = [],
        public int $limit = 25,
        public ?string $cursor = null,
        public bool $count = false,
        public array $facets = [],
    ) {
        foreach ([$searchFields, $fields, $facets] as $selection) {
            new FieldSelection($selection);
        }
        ProjectionInput::objects(items: $filters, class: SearchFilter::class, max: 64);
        ProjectionInput::objects(items: $sort, class: SearchSort::class, max: 16);

        if (($text === null) !== ($searchFields === []) || $text === '' || strlen($text ?? '') > 4096
            || $limit < 1 || $limit > 100 || count(array_unique(array_column($sort, 'field'))) !== count($sort)
            || ($cursor !== null && ($cursor === '' || strlen($cursor) > 16384))) {
            throw new InvalidArgumentException('Invalid search query.');
        }
    }
}
