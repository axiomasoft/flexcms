<?php

declare(strict_types=1);

namespace FlexCMS\Runtime;

use Illuminate\Console\Command;

final class ProgressCheckCommand extends Command
{
    protected $signature = 'runtime:progress-check {role}';

    protected $description = 'Check recent process progress';

    public function handle(ProgressHeartbeat $heartbeat): int
    {
        $role = $this->argument('role');

        return is_string($role) && $heartbeat->isFresh($role) ? self::SUCCESS : self::FAILURE;
    }
}
