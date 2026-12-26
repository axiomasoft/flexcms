<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Bootstrap\Data;

final class LockHandle
{
    /**
     * @param  resource|null  $stream
     */
    public function __construct(
        public readonly string $lockPath,
        public readonly string $operationId,
        public readonly int $pid,
        public readonly string $token,
        private mixed $stream,
        private bool $released = false,
    ) {}

    public function isHeld(): bool
    {
        return ! $this->released && is_resource($this->stream);
    }

    /**
     * @return resource|null
     */
    public function stream(): mixed
    {
        return is_resource($this->stream) ? $this->stream : null;
    }

    public function markReleased(): void
    {
        $this->released = true;
        $this->stream = null;
    }
}
