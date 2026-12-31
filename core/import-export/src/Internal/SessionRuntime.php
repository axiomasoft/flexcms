<?php

declare(strict_types=1);

namespace Flex\ImportExport\Internal;

use Flex\Foundation\Context\Contracts\CurrentWorkScope;
use Flex\Foundation\Context\Exceptions\ScopeContextMismatch;
use Flex\Foundation\Context\Exceptions\ScopeStale;
use Flex\Foundation\Data\Data\DataScope;
use Flex\ImportExport\Exceptions\SessionUnavailable;
use Illuminate\Database\ConnectionInterface;
use Packman\Attributes\Internal;

/** A retained session cannot carry database authority across tenant switches. */
#[Internal]
final readonly class SessionRuntime
{
    public function __construct(private CurrentWorkScope $current, private ?string $transferId = null, private ?string $exportRequest = null) {}

    public function forTransfer(string $transferId, ?string $exportRequest = null): self
    {
        return new self(current: $this->current, transferId: $transferId, exportRequest: $exportRequest);
    }

    public function assertTransfer(string $transferId): void
    {
        if ($this->transferId !== null && $this->transferId !== $transferId) {
            throw new SessionUnavailable('The runner belongs to another transfer session.');
        }
    }

    public function assertExport(string $request): void
    {
        if ($this->exportRequest !== $request) {
            throw new SessionUnavailable('The export inputs differ from the session request.');
        }
    }

    public function assertCurrent(ConnectionInterface $connection, DataScope $scope): void
    {
        try {
            $this->current->assert(scope: $scope, connection: $connection);
        } catch (ScopeContextMismatch|ScopeStale $exception) {
            throw new SessionUnavailable('The transfer session does not belong to the active tenant connection.', previous: $exception);
        }
    }
}
