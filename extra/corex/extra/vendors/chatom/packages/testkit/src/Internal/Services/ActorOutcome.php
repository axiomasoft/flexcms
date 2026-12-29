<?php

declare(strict_types=1);

namespace Chatom\Testkit\Internal\Services;

use Packman\Attributes\Internal;

#[Internal]
final readonly class ActorOutcome
{
    public function __construct(
        public string $actor,
        public string $status,
        public ?int $backendPid,
        public ?int $osPid,
        public ?string $sqlstate,
        public ?string $message,
    ) {}

    /**
     * @return array<string, int|string|null>
     */
    public function toReceipt(): array
    {
        return [
            'actor' => $this->actor,
            'status' => $this->status,
            'backend_pid' => $this->backendPid,
            'os_pid' => $this->osPid,
            'sqlstate' => $this->sqlstate,
            'message' => $this->message,
        ];
    }
}
