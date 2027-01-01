<?php

declare(strict_types=1);

namespace Flex\Tenancy\Account\Laravel;

use Flex\Tenancy\Account\Internal\Models\Account;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * @flex-model-extension Exact Account Eloquent relationship composition.
 * The calling model supplies foreign/local keys; related model stays owner-private.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final class AccountRelations
{
    /** @return class-string<Model> Eloquent metadata for integrations that require a model definition. */
    public static function modelClass(): string
    {
        return Account::class;
    }

    /** @template TModel of Model
     * @param  TModel  $model
     * @return BelongsTo<covariant Model, TModel>
     */
    public static function belongsTo(Model $model, ?string $foreignKey = null, ?string $ownerKey = null, ?string $relation = null): BelongsTo
    {
        $relationResult = $model->belongsTo(Account::class, $foreignKey, $ownerKey, $relation);

        return $relationResult;
    }
}
