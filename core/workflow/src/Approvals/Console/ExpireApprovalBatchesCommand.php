<?php

declare(strict_types=1);

namespace Flex\Workflow\Approvals\Console;

use Flex\Workflow\Approvals\ApprovalBatchRepository;
use Illuminate\Console\Command;

final class ExpireApprovalBatchesCommand extends Command
{
    #[\Override]
    protected $signature = 'flex:approvals:expire {--json : Emit machine-readable JSON output}';

    #[\Override]
    protected $description = 'Expire overdue pending and approved workflow approval batches.';

    public function handle(ApprovalBatchRepository $approvals): int
    {
        $expired = $approvals->expirePending();

        if ($this->option('json')) {
            $this->line(json_encode([
                'ok' => true,
                'expired' => $expired,
            ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        }

        $this->info("Expired {$expired} approval batch(es).");

        return self::SUCCESS;
    }
}
