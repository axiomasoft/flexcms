<?php

declare(strict_types=1);

namespace Flex\Search\Internal\Index;

use Flex\Foundation\Context\Contracts\CurrentWorkScope;
use Flex\Foundation\Context\Contracts\ProviderEffectLedger;
use Flex\Foundation\Context\Contracts\ProviderEffectRecovery;
use Flex\Foundation\Context\Exceptions\ScopeContextMismatch;
use Flex\Foundation\Context\Exceptions\ScopeStale;
use Flex\Search\Index\Contracts\IndexLookupAccess;
use Flex\Search\Index\Data\IndexBatch;
use Illuminate\Database\DatabaseManager;
use Packman\Attributes\Internal;

#[Internal]
final readonly class VerifiedIndexLookup implements IndexLookupAccess
{
    public function __construct(private DatabaseManager $database, private CurrentWorkScope $current,
        private ProviderEffectLedger $effects, private ProviderEffectRecovery $recovery) {}

    public function assert(IndexBatch $batch): void
    {
        $connection = $this->database->connection();

        try {
            $this->current->assert(scope: $batch->target->scope, connection: $connection);
        } catch (ScopeContextMismatch|ScopeStale $closed) {
            $status = $this->effects->inspect(Submission::effectFor($batch));

            if ($status === null || $status->ownerRef !== $batch->submissionId || $status->digest !== Submission::digest($batch)
                || get_object_vars($batch->target->scope) !== get_object_vars($status->ticket->scope)) {
                throw $closed;
            }
            $this->recovery->assertReceipt(status: $status, connection: $connection);
        }
    }
}
