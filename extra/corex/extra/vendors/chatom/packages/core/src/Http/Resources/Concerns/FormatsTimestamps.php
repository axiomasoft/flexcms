<?php

declare(strict_types=1);

namespace Chatom\Http\Resources\Concerns;

use Chatom\Support\Internal\Values;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Formats a model timestamp attribute as ISO-8601, reading it through
 * getAttribute() so a column not declared on the model's @property map (the
 * framework-managed created_at/updated_at) still serialises cleanly without
 * tripping static analysis on a magic property access.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
trait FormatsTimestamps
{
    protected function isoAttribute(string $key): ?string
    {
        /** @var Model $model */
        $model = $this->resource;

        $value = $model->getAttribute($key);

        return $value instanceof Carbon ? $value->toIso8601String() : null;
    }

    protected function stringId(string $key): ?string
    {
        /** @var Model $model */
        $model = $this->resource;

        $value = $model->getAttribute($key);

        return $value === null || $value === '' ? null : Values::string($value);
    }
}
