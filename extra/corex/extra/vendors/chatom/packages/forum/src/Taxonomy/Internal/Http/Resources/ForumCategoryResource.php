<?php

declare(strict_types=1);

namespace Chatom\Forum\Taxonomy\Internal\Http\Resources;

use Chatom\Forum\Taxonomy\Internal\Models\ForumCategory;
use Chatom\Http\Resources\Concerns\FormatsTimestamps;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Packman\Attributes\Internal;

/**
 * The API shape of a forum category — the security/IA boundary of the taxonomy.
 * Read-only transformation of an already-loaded ForumCategory; no queries, no
 * authorization here (the controller authorizes).
 *
 * @mixin ForumCategory
 */
#[Internal]
final class ForumCategoryResource extends JsonResource
{
    use FormatsTimestamps;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => (string) $this->id,
            'parent_id' => $this->parent_id !== null ? (string) $this->parent_id : null,
            'slug' => $this->slug,
            'title' => $this->title,
            'position' => $this->position,
            'config' => $this->config,
            'created_at' => $this->isoAttribute('created_at'),
            'updated_at' => $this->isoAttribute('updated_at'),
        ];
    }
}
