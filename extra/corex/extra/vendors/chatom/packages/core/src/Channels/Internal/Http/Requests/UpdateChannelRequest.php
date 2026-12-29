<?php

declare(strict_types=1);

namespace Chatom\Channels\Internal\Http\Requests;

use Chatom\Http\Internal\Requests\BoundedJsonPayload;
use Chatom\Http\Internal\Requests\Concerns\ReadsExpectedRevision;
use Chatom\Http\Requests\ChatomFormRequest;
use Packman\Attributes\Internal;

/**
 * Validates a partial channel update. Only the mutable presentation attributes
 * are accepted; structural columns (type, id, ownership) are not editable here.
 */
#[Internal]
final class UpdateChannelRequest extends ChatomFormRequest
{
    use ReadsExpectedRevision;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'settings' => ['sometimes', 'array', BoundedJsonPayload::rule()],
            'extra_data' => ['sometimes', 'array', BoundedJsonPayload::rule(), BoundedJsonPayload::rejectReservedKeys()],
            'revision' => ['required', 'integer', 'min:1'],
        ];
    }

    /**
     * The whitelisted set of attributes to apply to the channel.
     *
     * @return array<string, mixed>
     */
    public function channelAttributes(): array
    {
        /** @var array<string, mixed> $validated */
        $validated = $this->validated();

        return array_intersect_key($validated, array_flip(['name', 'settings', 'extra_data']));
    }
}
