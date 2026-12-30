<?php

declare(strict_types=1);

namespace FlexCMS\Outbox\DirtySet;

use Closure;
use Illuminate\Database\ConnectionInterface;

/**
 * Active tenant DB target scanned by ReconciliationSweeper.
 */
final readonly class ActiveAccountTarget
{
    /**
     * @param  (Closure(): ConnectionInterface)|null  $connect
     */
    public function __construct(
        public string $accountId,
        public ?ConnectionInterface $db = null,
        public ?Closure $connect = null,
    ) {}

    public function connection(): ConnectionInterface
    {
        if ($this->db !== null) {
            return $this->db;
        }

        if ($this->connect !== null) {
            return ($this->connect)();
        }

        throw new \LogicException(sprintf('ActiveAccountTarget for account "%s" has neither db nor connect closure.', $this->accountId));
    }
}
