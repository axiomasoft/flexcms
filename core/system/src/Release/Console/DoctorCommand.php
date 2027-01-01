<?php

declare(strict_types=1);

namespace Flex\System\Release\Console;

use Flex\Foundation\Foundation\Contracts\DoctorCheck;
use Flex\Foundation\Foundation\Contracts\DoctorWarningCheck;
use Flex\Foundation\Messaging\Contracts\OutboxHealthReader;
use Flex\System\Release\WriteBarrier;
use Illuminate\Console\Command;

final class DoctorCommand extends Command
{
    protected $signature = 'flex:doctor
        {--public-path= : Override public directory path for inspection}
        {--json : Emit machine-readable JSON output}';

    protected $description = 'Inspect FlexCMS installation hygiene, leftover Stage-1 installer, PHP extensions, write barrier, and optional features.';

    public function handle(WriteBarrier $barrier): int
    {
        $publicOpt = $this->option('public-path');
        $publicPath = is_string($publicOpt) && $publicOpt !== ''
            ? rtrim($publicOpt, '/')
            : $this->laravel->publicPath();

        $errors = [];
        $warnings = [];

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

        $failedOutboxEvents = 0;
        if ($this->laravel->bound(OutboxHealthReader::class)) {
            $failedOutboxEvents = $this->laravel->make(OutboxHealthReader::class)->failedEventCount();
            if ($failedOutboxEvents > 0) {
                $errors[] = sprintf(
                    'outbox_failed_events: %d exhausted outbox event(s) in sys_outbox_events require operator inspection.',
                    $failedOutboxEvents,
                );
            }
        }

        $seenChecks = [];
        foreach ($this->laravel->tagged(DoctorCheck::class) as $check) {
            if ($check instanceof DoctorCheck && ! isset($seenChecks[$check::class])) {
                $seenChecks[$check::class] = true;
                foreach ($check->check() as $error) {
                    $errors[] = $error;
                }
                if ($check instanceof DoctorWarningCheck) {
                    foreach ($check->warnings() as $warning) {
                        $warnings[] = $warning;
                    }
                }
            }
        }

        $disabledFeatures = $this->disabledOptionalFeatures();

        if ($this->option('json') === true) {
            $this->line(json_encode([
                'ok' => $errors === [],
                'errors' => $errors,
                'warnings' => $warnings,
                'failedOutboxEvents' => $failedOutboxEvents,
                'disabledFeatures' => $disabledFeatures,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

            return $errors === [] ? self::SUCCESS : self::FAILURE;
        }

        foreach ($warnings as $warning) {
            $this->warn($warning);
        }

        if ($errors !== []) {
            foreach ($errors as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        if ($disabledFeatures !== []) {
            $this->line('Disabled optional features: '.implode(', ', $disabledFeatures));
        }

        $this->info('flex:doctor OK');

        return self::SUCCESS;
    }

    /** @return list<string> */
    private function disabledOptionalFeatures(): array
    {
        if (! $this->laravel->bound('config')) {
            return [];
        }

        $features = $this->laravel->make('config')->get('flexcms.optional_features', []);
        if (! is_array($features)) {
            return [];
        }

        $disabled = [];
        foreach ($features as $name => $binding) {
            if (is_string($name) && $name !== '' && is_string($binding) && $binding !== '' && ! $this->laravel->bound($binding)) {
                $disabled[] = $name;
            }
        }
        sort($disabled, SORT_STRING);

        return $disabled;
    }
}
