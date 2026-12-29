<?php

declare(strict_types=1);

namespace Chatom\Channels\Internal\Http\Requests;

use Chatom\Actors\Data\ActorRef;
use Chatom\Http\Internal\Requests\BoundedJsonPayload;
use Chatom\Http\Requests\ChatomFormRequest;
use Packman\Attributes\Internal;

/**
 * Validates a create-channel payload. The creator is the resolved actor (request
 * attribute), not a body field, so it cannot be spoofed.
 */
#[Internal]
final class CreateChannelRequest extends ChatomFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'type' => ['required', 'string'],
            'name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'space' => ['sometimes', 'nullable', 'string'],
            'member_ids' => ['sometimes', 'array', 'max:1000'],
            'member_ids.*' => ['string', 'min:1', 'max:64'],
            'members' => ['sometimes', 'array', 'max:1000'],
            'members.*' => ['array:type,id'],
            'members.*.type' => ['required', 'string', 'regex:'.ActorRef::TYPE_PATTERN],
            'members.*.id' => ['required', 'string', 'min:1', 'max:64'],
            'settings' => ['sometimes', 'array', BoundedJsonPayload::rule()],
            'extra_data' => ['sometimes', 'array', BoundedJsonPayload::rule(), BoundedJsonPayload::rejectReservedKeys()],
        ];
    }

    /**
     * The members to seat besides the creator: `members` are ActorRefs, `member_ids` the shorthand for actors of the
     * default type `user`, in that order and without repeats.
     *
     * @return list<ActorRef>
     */
    public function memberRefs(): array
    {
        $refs = [];

        /** @var list<array{type: string, id: string}> $members */
        $members = $this->validated('members', []);
        foreach ($members as $member) {
            $ref = ActorRef::of($member['type'], $member['id']);
            $refs[(string) $ref] = $ref;
        }

        /** @var list<string> $ids */
        $ids = $this->validated('member_ids', []);
        foreach ($ids as $id) {
            $ref = ActorRef::of(ActorRef::USER, $id);
            $refs[(string) $ref] ??= $ref;
        }

        return array_values($refs);
    }

    /**
     * @return array<string, mixed>
     */
    public function settingsPayload(): array
    {
        /** @var array<string, mixed> $settings */
        $settings = $this->validated('settings', []);

        return $settings;
    }

    /**
     * @return array<string, mixed>
     */
    public function extraDataPayload(): array
    {
        /** @var array<string, mixed> $extra */
        $extra = $this->validated('extra_data', []);

        return $extra;
    }
}
