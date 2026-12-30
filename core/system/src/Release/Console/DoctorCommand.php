<?php

declare(strict_types=1);

namespace FlexCMS\System\Release\Console;

use FlexCMS\System\Release\WriteBarrier;
use Illuminate\Console\Command;

final class DoctorCommand extends Command
{
    protected $signature = 'flex:doctor
        {--public-path= : Override public directory path for inspection}';

    protected $description = 'Inspect FlexCMS installation hygiene, leftover Stage-1 installer, PHP extensions, and write barrier.';

    public function handle(WriteBarrier $barrier): int
    {
        $publicOpt = $this->option('public-path');
        $publicPath = is_string($publicOpt) && $publicOpt !== ''
            ? rtrim($publicOpt, '/')
            : $this->laravel->publicPath();

        $errors = [];

        $setupFile = $publicPath.'/flex-setup.php';
        if (file_exists($setupFile) || is_link($setupFile)) {
            $errors[] = 'leftover_setup_installer: '.$setupFile.' must be removed after Stage-1 install (TTL 30m).';
        }

        if (! extension_loaded('sodium')) {
            $errors[] = 'missing_extension: ext-sodium is required.';
        }

        if ($barrier->isWriteBlocked()) {
            $errors[] = 'write_barrier_active: release write barrier is currently engaged.';
        }

        if ($errors !== []) {
            foreach ($errors as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        $this->info('flex:doctor OK');

        return self::SUCCESS;
    }
}
