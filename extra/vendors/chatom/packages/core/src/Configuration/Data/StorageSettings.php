<?php

declare(strict_types=1);

namespace Chatom\Configuration\Data;

use Chatom\Configuration\Exceptions\FrozenDefinitionException;
use Illuminate\Database\Eloquent\Model;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class StorageSettings
{
    /**
     * @param  array<string, string>  $tables
     * @param  array<string, class-string<Model>>  $models
     */
    public function __construct(
        public array $tables,
        public array $models,
    ) {}

    public function table(string $key): string
    {
        return $this->tables[$key] ?? "chatom_{$key}";
    }

    /** @return class-string<Model> */
    public function model(string $entity): string
    {
        return $this->models[$entity] ?? throw FrozenDefinitionException::forMessage("Compiled storage has no model for [{$entity}].");
    }
}
