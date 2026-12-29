<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Models\Internal\Concerns;

use Chatom\Configuration\Data\IdStrategySettings;
use Packman\Attributes\Internal;

/** Key type follows the id strategy of the space that owns the webhook table. */
#[Internal]
trait FollowsSpaceKeys
{
    /** Null keeps the global default of the default space. */
    private ?string $spaceKeys = null;

    /**
     * @internal WebhookStorage only: a bigint space uses auto-increment keys and a string space generates its own.
     */
    public function followSpaceKeys(string $strategy): static
    {
        $this->spaceKeys = $strategy;
        $this->setKeyType($strategy === 'bigint' ? 'int' : 'string');
        $this->setIncrementing($strategy === 'bigint');

        return $this;
    }

    /** @param  array<string, mixed>  $attributes */
    public function newInstance($attributes = [], $exists = false): static
    {
        $model = parent::newInstance($attributes, $exists);

        return $this->spaceKeys === null ? $model : $model->followSpaceKeys($this->spaceKeys);
    }

    protected function chatomIdStrategyKey(): string
    {
        return $this->spaceKeys ?? static::chatomSettings(IdStrategySettings::class)->default->value;
    }
}
