<?php

declare(strict_types=1);

namespace Chatom\Diagnostics\Internal\Console;

use Chatom\Diagnostics\Data\DoctorFinding;
use Chatom\Diagnostics\Enums\Severity;
use Chatom\Diagnostics\Internal\Services\DoctorReportBuilder;
use Illuminate\Console\Command;
use Packman\Attributes\Internal;

/**
 * Checks one space: configuration, connection, schema, indexes, member-count drift, scheduled maintenance and every
 * plugin health check. Reads only and never prints secrets. Exits 1 when it finds at least one error, so it can guard
 * a deployment; `--json` prints the same report for tools.
 */
#[Internal]
final class DoctorCommand extends Command
{
    protected $signature = 'chatom:doctor
        {--space=default : Space id}
        {--require-durable-push : Require configured push to use durable delivery in this process}
        {--json : Print the report as JSON}';

    protected $description = 'Check the chatom configuration, schema, indexes, drift and workers of a space';

    public function handle(DoctorReportBuilder $builder): int
    {
        $space = $this->option('space');
        $report = $builder->build(is_string($space) && $space !== '' ? $space : null);

        if ($this->option('json') === true) {
            $this->line(json_encode($report->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

            return $report->ok ? self::SUCCESS : self::FAILURE;
        }

        $tenant = $report->slices['DOC-CONFIG']['tenant'] ?? null;
        $where = "space [{$report->space}]".(is_string($tenant) ? ", tenant [{$tenant}]" : '');

        if ($report->findings === []) {
            $this->components->info("chatom doctor found no problems in {$where}.");

            return self::SUCCESS;
        }

        $this->components->info("chatom doctor, {$where}:");

        foreach ($report->findings as $finding) {
            $this->writeFinding($finding);
        }

        $count = static fn (Severity $severity): int => count(array_filter(
            $report->findings,
            static fn (DoctorFinding $finding): bool => $finding->severity === $severity,
        ));
        $summary = "{$count(Severity::Error)} error(s), {$count(Severity::Warning)} warning(s), {$count(Severity::Info)} note(s).";
        $report->ok ? $this->components->info($summary) : $this->components->error($summary);

        return $report->ok ? self::SUCCESS : self::FAILURE;
    }

    private function writeFinding(DoctorFinding $finding): void
    {
        $line = "{$finding->message} <fg=gray>[{$finding->code}]</>";

        match ($finding->severity) {
            Severity::Error => $this->components->error($line),
            Severity::Warning => $this->components->warn($line),
            Severity::Info => $this->components->info($line),
        };

        if ($finding->remediation !== '') {
            $this->line("  <fg=gray>Fix:</> {$finding->remediation}");
            $this->newLine();
        }
    }
}
