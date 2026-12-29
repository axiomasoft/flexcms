<?php

declare(strict_types=1);

namespace Chatom\Documents\Internal\Http\Resources;

use Chatom\Documents\Data\ResolvedExtension;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Packman\Attributes\Internal;

/**
 * The API shape of one resolved extension instance, parallel to
 * companion resources. Read-only transformation of a ResolvedExtension value
 * object: the frontend matches each entry to a `content` extension node by
 * instanceId and renders it with the kind's per-engine component, falling back to
 * fallbackText when the kind is unknown. `data` is the resolved instance state —
 * for a stateful kind the child-row state merged onto the node snapshot.
 *
 * @mixin ResolvedExtension
 */
#[Internal]
final class ExtensionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var ResolvedExtension $extension */
        $extension = $this->resource;

        return $extension->toArray();
    }
}
