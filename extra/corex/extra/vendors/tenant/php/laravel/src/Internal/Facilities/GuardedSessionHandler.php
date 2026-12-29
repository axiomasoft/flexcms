<?php

declare(strict_types=1);

namespace Tenant\Laravel\Internal\Facilities;

use Closure;
use Packman\Attributes\Internal;
use SessionHandlerInterface;
use SessionIdInterface;
use SessionUpdateTimestampHandlerInterface;

/** @internal Wraps actual file/Redis handlers; native handles are never exposed. */
#[Internal]
final readonly class GuardedSessionHandler implements SessionHandlerInterface
{
    /** @param Closure(): void $check */
    public function __construct(private SessionHandlerInterface $delegate, private Closure $check) {}

    public function open(string $path, string $name): bool
    {
        ($this->check)();

        return $this->delegate->open($path, $name);
    }

    public function close(): bool
    {
        ($this->check)();

        return $this->delegate->close();
    }

    public function read(string $id): string|false
    {
        ($this->check)();

        return $this->delegate->read($id);
    }

    public function write(string $id, string $data): bool
    {
        ($this->check)();

        return $this->delegate->write($id, $data);
    }

    public function destroy(string $id): bool
    {
        ($this->check)();

        return $this->delegate->destroy($id);
    }

    public function gc(int $max_lifetime): int|false
    {
        ($this->check)();

        return $this->delegate->gc($max_lifetime);
    }

    /*
     * PHP 8.6 deprecates SessionHandlerInterface implementations without create_sid(), validateId() and
     * updateTimestamp(); PHP 9 requires them. Each method delegates when the wrapped handler implements the
     * optional interface and otherwise falls back to the behaviour of PHP's own default handler.
     */

    /** Without a delegate implementation: 40 random hex characters, the length Laravel's session store uses. */
    public function create_sid(): string
    {
        ($this->check)();

        return $this->delegate instanceof SessionIdInterface ? $this->delegate->create_sid() : bin2hex(random_bytes(20));
    }

    /** Without a delegate implementation: an ID is valid when the handler holds data for it. */
    public function validateId(string $id): bool
    {
        ($this->check)();
        if ($this->delegate instanceof SessionUpdateTimestampHandlerInterface) {
            return $this->delegate->validateId($id);
        }
        $data = $this->delegate->read($id);

        return $data !== false && $data !== '';
    }

    /** Without a delegate implementation: rewrite the unchanged data, which refreshes the timestamp. */
    public function updateTimestamp(string $id, string $data): bool
    {
        ($this->check)();

        return $this->delegate instanceof SessionUpdateTimestampHandlerInterface
            ? $this->delegate->updateTimestamp($id, $data)
            : $this->delegate->write($id, $data);
    }
}
