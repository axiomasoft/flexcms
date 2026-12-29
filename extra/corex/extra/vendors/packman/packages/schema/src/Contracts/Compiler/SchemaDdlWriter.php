<?php

declare(strict_types=1);

namespace Packman\Schema\Contracts\Compiler;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Schema\SpaceSchema;

/**
 * Public SPI sink receiving DDL operations emitted by {@see SpaceSchema} steps.
 */
#[Spi(kind: SpiKind::Implement, since: '1.1')]
interface SchemaDdlWriter
{
    public function connection(): Connection;

    /** @param  Closure(Blueprint): void  $define */
    public function create(string $table, Closure $define): void;

    /** @param  Closure(Blueprint): void  $define */
    public function alter(string $table, Closure $define): void;

    public function drop(string $table): void;

    public function createCheck(string $table, string $name, string $expression): void;

    public function dropCheck(string $table, string $name): void;

    public function createRawObject(string $kind, string $name, string $table, string $up, string $down): void;

    public function dropRawObject(string $kind, string $name, string $table, string $down): void;

    /** @param  Closure(Connection): void  $work */
    public function backfill(Closure $work): void;
}
