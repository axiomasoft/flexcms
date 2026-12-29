<?php

declare(strict_types=1);

namespace Chatom\Spaces\Contracts;

use Chatom\Spaces\Data\SpaceId;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Builder;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: '1.0')]
interface SpaceTransactions
{
    /**
     * @template R
     *
     * @param  Closure(): R  $work
     * @return R
     */
    public function run(SpaceId $space, Closure $work): mixed;

    /**
     * Resolve space through SpaceDefinitions; never interpret its value as a connection name.
     *
     * @param  Closure(): void  $callback
     */
    public function afterCommit(SpaceId $space, Closure $callback): void;

    public function connection(SpaceId $space): Connection;

    public function schema(SpaceId $space): Builder;

    public function assertSame(SpaceId $space, Model $model): void;
}
