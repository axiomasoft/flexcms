<?php

declare(strict_types=1);

namespace FlexCMS\Content\Console;

use FlexCMS\Content\Migration\SiteBundleImporter;
use FlexCMS\Sites\Contracts\SiteDirectory;
use FlexCMS\Sites\ResolveSite;
use FlexCMS\Sites\SiteInput;
use FlexCMS\Sites\SiteKey;
use FlexCMS\Sites\Viewer;
use Illuminate\Console\Command;

final class SiteImportCommand extends Command
{
    protected $signature = 'flexcms:site:import {domain : Target site domain} {file : Path to flexcms-site-bundle/1 JSON file} {--dry-run : Validate without writing}';

    protected $description = 'Import a portable flexcms-site-bundle/1 JSON file into a target site.';

    public function handle(ResolveSite $resolver, SiteDirectory $sites, SiteBundleImporter $importer): int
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
        $siteKey = $sites->findActiveSiteKeyByHost(SiteInput::normalize($domain));
        if (! $siteKey instanceof SiteKey) {
            $this->error("Active site not found for domain: {$domain}");

            return self::FAILURE;
        }
        $scope = $resolver->handle(SiteInput::registered($siteKey));
        /** @var array<string, mixed> $decoded */
        $report = $importer->import($scope, Viewer::guest(), $decoded, dryRun: $this->option('dry-run') === true);
        $this->output->writeln(json_encode($report->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        return $report->errors === [] ? self::SUCCESS : self::FAILURE;
    }
}
