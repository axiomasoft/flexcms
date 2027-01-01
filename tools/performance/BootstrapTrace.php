<?php

declare(strict_types=1);

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\BootProviders;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Foundation\Bootstrap\RegisterProviders;
use Symfony\Component\HttpFoundation\Response;

/** Test-only. Milestones are cumulative and include the cost of the probe itself. */
final class BootstrapTrace
{
    /** @var array<string, array<string, int|float>> */
    private array $marks = [];

    /** @var array<string, int> */
    private array $resolutions = [];

    public function __construct(private readonly Application $app, private readonly int $start)
    {
        $this->mark('application');
        $app->resolving(function (mixed $service): void {
            if (is_object($service)) {
                $name = $service::class;
                $this->resolutions[$name] = ($this->resolutions[$name] ?? 0) + 1;
            }
        });
        foreach ([LoadConfiguration::class, RegisterProviders::class, BootProviders::class] as $stage) {
            $app->afterBootstrapping($stage, fn () => $this->mark($stage));
        }
    }

    public function mark(string $stage): void
    {
        $this->marks[$stage] = [
            'ms' => (hrtime(true) - $this->start) / 1e6,
            'used_bytes' => memory_get_usage(),
            'files' => count(get_included_files()),
            'classes' => count(get_declared_classes()),
            'providers' => count($this->app->getLoadedProviders()),
            'resolutions' => array_sum($this->resolutions),
        ];
    }

    /**
     * @param  list<array{string, float|null}>  $queries
     * @return array<string, mixed>
     */
    public function report(Response $response, array $queries): array
    {
        $files = [];
        foreach (get_included_files() as $file) {
            $group = preg_match('~^/repo/((?:core|packages|vendor|extra/vendors)/[^/]+|app)/~', $file, $match) === 1
                ? $match[1] : 'other';
            $files[$group] = ($files[$group] ?? 0) + 1;
        }

        return [
            'status' => $response->getStatusCode(),
            'digest' => hash('sha256', (string) $response->getContent()),
            'stages' => $this->marks,
            'files' => $files,
            'providers' => array_keys($this->app->getLoadedProviders()),
            'resolutions' => $this->resolutions,
            'sql' => $queries,
            'config_cached' => $this->app->configurationIsCached(),
            'routes_cached' => $this->app->routesAreCached(),
        ];
    }
}
