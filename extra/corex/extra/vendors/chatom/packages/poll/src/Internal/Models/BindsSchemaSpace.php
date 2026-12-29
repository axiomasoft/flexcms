<?php

declare(strict_types=1);

namespace Chatom\Poll\Internal\Models;

use BackedEnum;
use Chatom\Configuration\Data\IdStrategySettings;
use Chatom\Messages\Models\Message;
use Chatom\Poll\Models\Internal\PollExtension;
use Chatom\Schema\Contracts\SchemaSpaceResolver;
use Chatom\Schema\Data\SchemaSpace;
use Illuminate\Database\Eloquent\Model;
use Packman\Attributes\Internal;
use UnitEnum;

/** Binds a poll model to one schema space, including relations created from it. */
#[Internal]
trait BindsSchemaSpace
{
    protected ?SchemaSpace $schemaSpace = null;

    public static function forSpace(SchemaSpace $space): static
    {
        $model = new static;
        $model->schemaSpace = $space;
        $model->setConnection($space->connection);
        $model->setTable($space->table(static::LOGICAL));
        $model->setIncrementing($space->idStrategy->value === 'bigint');
        $model->setKeyType($model->getIncrementing() ? 'int' : 'string');

        return $model;
    }

    public function newInstance($attributes = [], $exists = false): static
    {
        $model = parent::newInstance($attributes, $exists);
        $model->schemaSpace = $this->schemaSpace;
        $model->setKeyType($this->getKeyType());
        $model->setIncrementing($this->getIncrementing());

        return $model;
    }

    public function chatomSpaceId(): string
    {
        return ($this->schemaSpace ?? resolve(SchemaSpaceResolver::class)->resolve())->id;
    }

    protected function chatomIdStrategyKey(): string
    {
        return $this->schemaSpace?->idStrategy->value ?? resolve(IdStrategySettings::class)->default->value;
    }

    public function getConnectionName(): string
    {
        return match (true) {
            $this->connection instanceof BackedEnum => (string) $this->connection->value,
            $this->connection instanceof UnitEnum => $this->connection->name,
            default => $this->connection,
        } ?? ($this->schemaSpace ?? resolve(SchemaSpaceResolver::class)->resolve())->connection;
    }

    protected function newRelatedInstance($class): Model
    {
        $requestedClass = $class;

        if ($class === PollVote::class || $class === PollExtension::class) {
            $model = $class::forSpace($this->schemaSpace ?? resolve(SchemaSpaceResolver::class)->resolve());
            assert($model instanceof $requestedClass);

            return $model;
        }
        $model = parent::newRelatedInstance($class);

        if ($model instanceof Message) {
            $space = $this->schemaSpace ?? resolve(SchemaSpaceResolver::class)->resolve();
            $model->setConnection($space->connection);
            $model->setTable($space->table('messages'));
        }

        return $model;
    }

    public function getTable(): string
    {
        return $this->table ?? ($this->schemaSpace ?? resolve(SchemaSpaceResolver::class)->resolve())->table(static::LOGICAL);
    }
}
