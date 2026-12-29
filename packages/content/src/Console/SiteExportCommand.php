<?php

declare(strict_types=1);

namespace FlexCMS\Content\Console;

use FlexCMS\Content\Migration\SiteBundleExporter;
use FlexCMS\Sites\Contracts\SiteDirectory;
use FlexCMS\Sites\ResolveSite;
use FlexCMS\Sites\SiteInput;
use FlexCMS\Sites\SiteKey;
use Illuminate\Console\Command;

final class SiteExportCommand extends Command
{
    protected $signature = 'flexcms:site:export {domain : Site domain} {--locale= : Target locale} {--output= : Output JSON path}';

    protected $description = 'Export a site\'s pages, menus, and shared sections into a portable flexcms-site-bundle/1 JSON file.';

    public function handle(ResolveSite $resolver, SiteDirectory $sites, SiteBundleExporter $exporter): int
    {
        $domain = $this->argument('domain');
        $siteKey = $sites->findActiveSiteKeyByHost(SiteInput::normalize($domain));
        if (! $siteKey instanceof SiteKey) {
            $this->error("Active site not found for domain: {$domain}");

            return self::FAILURE;
        }
        $scope = $resolver->handle(SiteInput::registered($siteKey));
        $locale = is_string($this->option('locale')) && $this->option('locale') !== '' ? $this->option('locale') : $scope->locale;
        $bundle = $exporter->export($scope, $locale);
        $json = json_encode($bundle, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";

        $output = $this->option('output');
        if (is_string($output) && $output !== '') {
            file_put_contents($output, $json);
            $this->info("Exported site bundle to {$output}");

            return self::SUCCESS;
        }

        $this->output->write($json);

        return self::SUCCESS;
    }
}
