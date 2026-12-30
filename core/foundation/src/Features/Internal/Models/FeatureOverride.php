<?php

declare(strict_types=1);

namespace FlexCMS\Foundation\Features\Internal\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Packman\Attributes\Internal;

/**
 * Workspace/user/department override of a {@see FeatureFlag}
 * (sys_feature_overrides). `flag_id` cascades on flag delete (FK ON DELETE
 * CASCADE).
 *
 * @property string $id
 * @property string $flag_id
 * @property string $scope_type
 * @property string $scope_id
 * @property bool $is_enabled
 * @property array<array-key, mixed>|bool|float|int|string|null $payload
 *
 * @internal
 */
#[Internal]
final class FeatureOverride extends Model
{
    use HasUuids;

    protected $table = 'sys_feature_overrides';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'is_enabled' => 'bool',
            'payload' => 'json',
        ];
    }
}
