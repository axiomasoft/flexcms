<?php

declare(strict_types=1);

namespace Chatom\Diagnostics\Internal\Console;

use Chatom\Diagnostics\Internal\Services\AboutReport;
use Illuminate\Console\Command;
use Packman\Attributes\Internal;

/** Read-only "what is installed and enabled" report; the class name avoids a clash with Laravel's AboutCommand. */
#[Internal]
final class ChatomAboutCommand extends Command
{
    protected $signature = 'chatom:about {--json : Print the report as JSON}';

    protected $description = 'Show installed chatom packages, plugins, spaces, capabilities, the current tenant and cache status';

    public function handle(AboutReport $report): int
    {
        $data = $report->toArray();

        if ($this->option('json') === true) {
            $this->line(json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));

            return self::SUCCESS;
        }

        $this->components->twoColumnDetail('<fg=green;options=bold>Chatom</>', $data['version']);

        foreach ($data['packages'] as $name => $version) {
            $this->components->twoColumnDetail($name, $version);
        }

        $this->components->twoColumnDetail('Plugins', $this->list($data['plugins']));
        $this->components->twoColumnDetail('Disabled plugins', $this->list($data['disabled']));
        $this->components->twoColumnDetail('Spaces', $this->list($data['spaces']));
        $this->components->twoColumnDetail('Capabilities', (string) count($data['capabilities']));
        $this->components->twoColumnDetail('Tenant', AboutReport::tenantLabel($data['tenant']));
        $this->components->twoColumnDetail('Definitions cache', $data['cache']['cached'] ? 'cached' : 'not cached');

        return self::SUCCESS;
    }

    /** @param  list<string>  $items */
    private function list(array $items): string
    {
        return $items === [] ? '—' : implode(', ', $items);
    }
}
