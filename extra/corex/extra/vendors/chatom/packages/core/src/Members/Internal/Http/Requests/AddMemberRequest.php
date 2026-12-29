<?php

declare(strict_types=1);

namespace Chatom\Members\Internal\Http\Requests;

use Chatom\Actors\Data\ActorRef;
use Chatom\Http\Requests\ChatomFormRequest;
use Chatom\Members\Enums\MemberRole;
use Illuminate\Validation\Rules\Enum;
use Packman\Attributes\Internal;

/**
 * Validates adding a member to a channel: the target actor and their initial role. The target is an ActorRef
 * (`member: {type, id}`); `user_id` is the shorthand for an actor of the default type `user`, and the two are exclusive.
 */
#[Internal]
final class AddMemberRequest extends ChatomFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'user_id' => ['required_without:member', 'prohibits:member', 'string'],
            'member' => ['required_without:user_id', 'prohibits:user_id', 'array:type,id'],
            'member.type' => ['required_with:member', 'string', 'regex:'.ActorRef::TYPE_PATTERN],
            'member.id' => ['required_with:member', 'string', 'min:1', 'max:64'],
            'role' => ['sometimes', new Enum(MemberRole::class)],
        ];
    }

    public function target(): ActorRef
    {
        $member = $this->validated('member');

        if (is_array($member)) {
            /** @var array{type: string, id: string} $member */
            return ActorRef::of($member['type'], $member['id']);
        }

        /** @var string $userId */
        $userId = $this->validated('user_id');

        return ActorRef::of(ActorRef::USER, $userId);
    }

    public function role(): MemberRole
    {
        /** @var string|null $role */
        $role = $this->validated('role');

        return $role !== null ? MemberRole::from($role) : MemberRole::Member;
    }
}
