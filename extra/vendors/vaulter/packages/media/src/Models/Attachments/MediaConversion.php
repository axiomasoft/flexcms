<?php

declare(strict_types=1);

namespace Vaulter\Media\Models\Attachments;

use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Override;
use Packman\Attributes\Internal;
use Vaulter\Configuration\DatabaseOptions;
use Vaulter\Media\Configuration\MediaOptions;
use Vaulter\Media\Models\Cas\Blob;
use Vaulter\Models\Concerns\GuardsWrites;
use Vaulter\Models\Concerns\HasVaulterKeys;
use Vaulter\Models\Concerns\ResolvesVaulterConnection;

/**
 * Materialized conversion variant for a {@see MediaAttachment}, backed by its own CAS {@see Blob}
 * and pinned under `owner_type = media.conversion`.
 *
 * @property int|string  $id
 * @property int|string  $attachment_id
 * @property int|string  $blob_id
 * @property string      $conversion
 * @property string      $spec_hash
 * @property string      $mime_type
 * @property int         $size_bytes
 * @property int|null    $width
 * @property int|null    $height
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Internal]
final class MediaConversion extends Model
{
    use GuardsWrites;
    use HasVaulterKeys;
    use ResolvesVaulterConnection;

    /**
     * Fully guarded: writes flow through MediaConversionRepository inside VaulterDatabase::transaction().
     *
     * @var array<string>
     */
    protected $guarded = ['*'];

    #[Override]
    public function getTable(): string
    {
        return Container::getInstance()->make(DatabaseOptions::class)->table('media_conversions');
    }

    /** @return BelongsTo<MediaAttachment, $this> */
    public function attachment(): BelongsTo
    {
        return $this->belongsTo(MediaAttachment::class, 'attachment_id');
    }

    /** @return BelongsTo<Blob, $this> */
    public function blob(): BelongsTo
    {
        $model = Container::getInstance()->make(MediaOptions::class)->blobModel();

        return $this->belongsTo($model, 'blob_id');
    }

    /** @return array<string, string> */
    #[Override]
    protected function casts(): array
    {
        return [
            'size_bytes' => 'integer',
            'width' => 'integer',
            'height' => 'integer',
        ];
    }
}
