<?php

declare(strict_types=1);

namespace Chatom;

use Chatom\Channels\Contracts\Channels;
use Chatom\Documents\Contracts\Documents;
use Chatom\Members\Contracts\Members;
use Chatom\Mentions\Contracts\Mentions;
use Chatom\Messages\Contracts\Messages;
use Chatom\Pins\Contracts\Pins;
use Chatom\Reactions\Contracts\Reactions;
use Chatom\ReadState\Contracts\ReadState;
use Chatom\Realtime\Contracts\Realtime;
use Chatom\Spaces\Contracts\Spaces;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class Chatom
{
    public function __construct(
        private Spaces $spaces,
        private Channels $channels,
        private Members $members,
        private Messages $messages,
        private Reactions $reactions,
        private Pins $pins,
        private Mentions $mentions,
        private ReadState $readState,
        private Documents $documents,
        private Realtime $realtime,
    ) {}

    public function spaces(): Spaces
    {
        return $this->spaces;
    }

    public function channels(): Channels
    {
        return $this->channels;
    }

    public function members(): Members
    {
        return $this->members;
    }

    public function messages(): Messages
    {
        return $this->messages;
    }

    public function reactions(): Reactions
    {
        return $this->reactions;
    }

    public function pins(): Pins
    {
        return $this->pins;
    }

    public function mentions(): Mentions
    {
        return $this->mentions;
    }

    public function readState(): ReadState
    {
        return $this->readState;
    }

    public function documents(): Documents
    {
        return $this->documents;
    }

    public function realtime(): Realtime
    {
        return $this->realtime;
    }
}
