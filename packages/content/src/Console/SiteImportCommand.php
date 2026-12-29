<?php

declare(strict_types=1);

namespace FlexCMS\Content\Console;

use CoreX\Access\GuestPrincipal;
use CoreX\Context\ExecutionContext;
use FlexCMS\Content\Migration\SiteBundleImporter;
use FlexCMS\Site\Http\HostNormalizer;
use FlexCMS\Site\Http\ResolveSite;
use Illuminate\Console\Command;

final class SiteImportCommand extends Command
{
    protected $signature = 'flexcms:site:import {domain : Target site domain} {file : Path to flexcms-site-bundle/1 JSON file} {--dry-run : Validate without writing}';

    protected $description = 'Import a portable flexcms-site-bundle/1 JSON file into a target site.';

    public function handle(ResolveSite $resolver, SiteBundleImporter $importer): int
    {
        $file = $this->argument('file');
        if (! is_file($file)) {
            $this->error("Bundle file not found: {$file}");

            return self::FAILURE;
        }

        $decoded = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($decoded)) {
            $this->error('Bundle JSON must decode to an object.');

            return self::FAILURE;
        }

        $domain = $this->argument('domain');
        if (! app()->bound(ExecutionContext::class)) {
            $this->error("ExecutionContext is not bound for domain: {$domain}");

            return self::FAILURE;
        }
        $scope = app(ExecutionContext::class);
        $resolver->resolve($scope->installationId, HostNormalizer::normalizeHost($domain));
        /** @var array<string, mixed> $decoded */
        $report = $importer->import($scope, GuestPrincipal::instance(), $decoded, dryRun: $this->option('dry-run') === true);
        $this->output->writeln(json_encode($report->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        return $report->errors === [] ? self::SUCCESS : self::FAILURE;
    }
}
