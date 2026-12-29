<?php

declare(strict_types=1);

namespace Chatom\Support\Internal\Models\Concerns;

use Illuminate\Database\Eloquent\Casts\AsArrayObject;
use Illuminate\Database\Eloquent\Model;
use Packman\Attributes\Internal;

/**
 * Casts the optional `extra_data` jsonb escape-hatch  to a mutable
 * ArrayObject. AsArrayObject leaves a null column as null and only materialises
 * on access, so reads stay null-safe and nested writes persist.
 *
 * @mixin Model
 */
#[Internal]
trait HasExtraData
{
    /**
     * Merge the extra_data cast into the model's cast map.
     */
    public function initializeHasExtraData(): void
    {
        $this->mergeCasts(['extra_data' => AsArrayObject::class]);
    }
}
