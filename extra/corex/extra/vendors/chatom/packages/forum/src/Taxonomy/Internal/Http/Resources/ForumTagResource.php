<?php

declare(strict_types=1);

namespace Chatom\Forum\Taxonomy\Internal\Http\Resources;

use Chatom\Forum\Taxonomy\Internal\Models\ForumTag;
use Chatom\Http\Resources\Concerns\FormatsTimestamps;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Packman\Attributes\Internal;

/**
 * The API shape of a forum tag — a cross-cutting facet, NOT a security boundary.
 * `is_restricted` tells the client a tag is gated by the manage-tags grant for
 * APPLYING; it never affects who may SEE a topic carrying it. Read-only transform of
 * an already-loaded ForumTag.
 *
 * @mixin ForumTag
 */
#[Internal]
final class ForumTagResource extends JsonResource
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
            'type' => $this->type->value,
            'is_restricted' => $this->is_restricted,
            'created_at' => $this->isoAttribute('created_at'),
            'updated_at' => $this->isoAttribute('updated_at'),
        ];
    }
}
