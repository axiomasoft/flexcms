<?php

declare(strict_types=1);

namespace Vaulter\Media\Models\Attachments;

use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Override;
use Packman\Attributes\Internal;
use Vaulter\Configuration\DatabaseOptions;
use Vaulter\Media\Configuration\MediaOptions;
use Vaulter\Media\Contracts\Cas\BlobPins;
use Vaulter\Media\Models\Cas\Blob;
use Vaulter\Models\Concerns\GuardsWrites;
use Vaulter\Models\Concerns\HasVaulterKeys;
use Vaulter\Models\Concerns\ResolvesVaulterConnection;

/**
 * Polymorphic zero-copy link from a host Eloquent model to a CAS {@see Blob} within a named
 * collection slot. Liveness of the target blob is enforced by {@see BlobPins}
 * (`owner_type = media.attachment`) in the same transaction as every write or deletion.
 *
 * @property int|string                $id
 * @property int|string|null           $tenant_id
 * @property string                    $model_type
 * @property int|string                $model_id
 * @property string                    $collection
 * @property int|string                $blob_id
 * @property string                    $name
 * @property string                    $file_name
 * @property string                    $mime_type
 * @property int                       $size_bytes
 * @property int|null                  $width
 * @property int|null                  $height
 * @property string|float|null         $focal_x
 * @property string|float|null         $focal_y
 * @property int                       $sort_order
 * @property array<string, mixed>|null $custom_properties
 * @property Carbon|null               $created_at
 * @property Carbon|null               $updated_at
 */
#[Internal]
final class MediaAttachment extends Model
{
    use GuardsWrites;
    use HasVaulterKeys;
    use ResolvesVaulterConnection;

    /**
     * Fully guarded: writes flow through MediaAttachmentRepository inside VaulterDatabase::transaction().
     *
     * @var array<string>
     */
    protected $guarded = ['*'];

    #[Override]
    public function getTable(): string
    {
        return Container::getInstance()->make(DatabaseOptions::class)->table('media_attachments');
    }

    /** @return BelongsTo<Blob, $this> */
    public function blob(): BelongsTo
    {
        $model = Container::getInstance()->make(MediaOptions::class)->blobModel();

        return $this->belongsTo($model, 'blob_id');
    }

    /** @return HasMany<MediaConversion, $this> */
    public function conversions(): HasMany
    {
        return $this->hasMany(MediaConversion::class, 'attachment_id');
    }

    /** @return array<string, string> */
    #[Override]
    protected function casts(): array
    {
        return [
            'size_bytes' => 'integer',
            'width' => 'integer',
            'height' => 'integer',
            'sort_order' => 'integer',
            'custom_properties' => 'array',
        ];
    }
}
