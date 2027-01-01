<?php

declare(strict_types=1);

namespace Flex\Publication\Console;

use Flex\Render\Themes\ThemeAuditor;
use Illuminate\Console\Command;

/**
 * Audits `themes/` and `studio/` manifests, token palettes, Blade templates, and block override safety.
 */
final class ThemeAuditCommand extends Command
{
    #[\Override]
    protected $signature = 'flex:theme:audit
        {--path=* : Optional custom directories to audit instead of themes/ and studio/}
        {--strict : Fail when warnings are present in addition to errors}
        {--json : Emit machine-readable JSON report}';

    #[\Override]
    protected $description = 'Audits FlexCMS themes, token manifests, and Blade block templates for safety and contract compliance.';

    public function handle(ThemeAuditor $auditor): int
    {
        $basePath = $this->laravel->basePath();
        $rawPaths = $this->option('path');
        $scanRoots = [];

        if ($rawPaths !== []) {
            foreach ($rawPaths as $p) {
                if (! is_string($p) || trim($p) === '') {
                    continue;
                }
                $trimmed = trim($p);
                $scanRoots[] = str_starts_with($trimmed, '/') ? $trimmed : $basePath.'/'.$trimmed;
            }
        } else {
            foreach (['themes', 'studio'] as $defaultDir) {
                $abs = $basePath.'/'.$defaultDir;
                if (is_dir($abs)) {
                    $scanRoots[] = $abs;
                }
            }
        }

        $report = $auditor->audit($scanRoots, $basePath);
        $strict = $this->option('strict') === true;
        $passed = $strict ? ($report['ok'] && $report['issues'] === []) : $report['ok'];
        $payload = $report + ['strict' => $strict, 'passed' => $passed];

        if ($this->option('json') === true) {
            $this->output->writeln(json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

            return $passed ? self::SUCCESS : self::FAILURE;
        }

        $this->info(sprintf(
            'Theme Audit: %d themes, %d templates, %d issues (%s)',
            $report['themesChecked'],
            $report['templatesChecked'],
            count($report['issues']),
            $passed ? 'PASS' : 'FAIL',
        ));
        foreach ($report['issues'] as $issue) {
            $line = sprintf('[%s] %s (%s): %s', strtoupper($issue['severity']), $issue['file'], $issue['code'], $issue['message']);
            if ($issue['severity'] === 'error') {
                $this->error($line);
            } else {
                $this->warn($line);
            }
        }

        return $passed ? self::SUCCESS : self::FAILURE;
    }
}
