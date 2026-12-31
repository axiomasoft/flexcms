<?php

declare(strict_types=1);

namespace Flex\Tenancy\Identity\Internal\Jobs;

use Flex\Foundation\Data\Data\DataScope;
use Flex\Tenancy\Identity\Contracts\IdentitySyncer;
use Flex\Tenancy\Identity\Internal\DatabaseIdentitySyncer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Packman\Attributes\Internal;

/**
 * One fan-out unit ({@see IdentitySyncer::fanOut()}) — each account
 * gets its own queued job, so one failing sync sets that account's
 * `sync_status=failed` without blocking the others (they are independent
 * queue entries, not a single loop).
 */
#[Internal]
final class SyncIdentityToAccount implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public function __construct(
        public readonly string $identityId,
        public readonly DataScope $scope,
    ) {}

    public function handle(DatabaseIdentitySyncer $syncer): void
    {
        $syncer->syncCaptured(identityId: $this->identityId, scope: $this->scope);
    }
}
