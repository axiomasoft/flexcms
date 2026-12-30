<?php

declare(strict_types=1);

namespace FlexCMS\Search\Internal\Index;

use FlexCMS\Foundation\Context\Contracts\CurrentWorkScope;
use FlexCMS\Foundation\Context\Contracts\ProviderEffectLedger;
use FlexCMS\Foundation\Context\Contracts\ProviderEffectRecovery;
use FlexCMS\Foundation\Context\Exceptions\ScopeContextMismatch;
use FlexCMS\Foundation\Context\Exceptions\ScopeStale;
use FlexCMS\Search\Index\Contracts\IndexLookupAccess;
use FlexCMS\Search\Index\Data\IndexBatch;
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
