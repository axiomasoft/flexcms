<?php

declare(strict_types=1);

namespace FlexCMS\Operations\Pagination\Contracts;

use FlexCMS\Operations\Pagination\Data\CursorPosition;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: '1.0')]
interface CursorCodec
{
    /**
     * @param  array<string, mixed>  $filters
     * @param  list<string>  $fields
     * @param  list<string|int|float|bool|null>  $values
     */
    public function encode(OrderingRegistry $registry, string $accountId, ?string $workspaceId, string $apiMajor, string $operationId, array $filters, array $fields, string $orderingId, array $values): string;

    /**
     * @param  array<string, mixed>  $filters
     * @param  list<string>  $fields
     */
    public function decode(string $cursor, OrderingRegistry $registry, string $accountId, ?string $workspaceId, string $apiMajor, string $operationId, array $filters, array $fields, string $orderingId): CursorPosition;
}
