<?php

declare(strict_types=1);

namespace Flex\Setup;

use Closure;
use Flex\Bootstrapper\Preflight;
use Flex\Foundation\Context\ContextStateHolder;
use Flex\Setup\Contracts\SetupStepContributor;
use Flex\Setup\Data\PublishedHome;
use Flex\Setup\InstallFailure as Guard;
use Flex\Setup\Release\ReleaseProfile;
use Flex\Trust\Verify\CanonicalJson as Json;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Container\Attributes\Tag;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Contracts\Queue\Factory as QueueFactory;
use Illuminate\Database\DatabaseManager;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Packman\Panels\Builder\Panel;
use Packman\Panels\Contracts\Registry\PanelRegistry;

final readonly class ProbeInstall
{
    /** @param iterable<SetupStepContributor> $contributors */
    public function __construct(
        private Application $application,
        private DatabaseManager $database,
        private Schedule $schedule,
        private QueueFactory $queues,
        private HttpKernel $kernel,
        private ContextStateHolder $holder,
        private Dispatcher $events,
        #[Tag(SetupStepContributor::class)] private iterable $contributors,
        private ?PanelRegistry $panels = null,
    ) {}

    /** @return array<string, mixed> */
    public static function environment(string $root): array
    {
        $extensions = [...Preflight::BASE_EXTENSIONS, ...Preflight::PROFILE_EXTENSIONS];
        Guard::check(array_all($extensions, static fn (string $name): bool => extension_loaded($name)), 'missing_extensions');

        return ['php' => PHP_VERSION, 'plan' => hash_file('sha256', $root.'/bootstrap/plan.json'),
            'public' => realpath($root.'/public'), 'extensions' => $extensions, 'sapi' => PHP_SAPI];
    }

    /** @param array<string, class-string> $modules */
    public function preflight(InstallPlan $plan, array $modules): void
    {
        $root = $this->application->basePath();
        Guard::check(file_get_contents($this->application->bootstrapPath(ReleaseProfile::REGISTRY_FILE)) === Json::encode($modules), 'profile_registry');
        $cli = self::environment($root);
        if (Fpm::isAvailable()) {
            $cli['sapi'] = 'fpm-fcgi';
            Fpm::run($plan, $root, $this->events, static function (Fpm $fpm) use ($cli): void {
                [$status, $json] = $fpm->request('/_environment');
                Guard::check($status === 200 && json_decode($json, true) === $cli, 'fpm_environment');
            });

            return;
        }

        Guard::check(! $this->application->environment('production') || $plan->intent->testOnly, 'fpm_unavailable');
        $actual = self::environment($root);
        Guard::check($actual === $cli, 'fpm_environment');
    }

    /**
     * @return array<string, mixed>
     */
    public function check(InstallPlan $plan, PublishedHome $publication): array
    {
        $intent = $plan->intent;
        $current = $intent->location->currentLink;
        $plan->boundary('before.current');
        if (! is_link($current)) {
            Guard::check(! file_exists($current) && @symlink($this->application->basePath(), $current), 'current_switch');
        }
        Guard::check(readlink($current) === $this->application->basePath() && realpath($current.'/public') === $this->application->publicPath(), 'current_mismatch');
        $plan->boundary('after.current');
        $plan->boundary('before.probe');
        $seen = false;
        $task = $this->schedule->call(function () use (&$seen): void {
            $seen = $this->database->connection()->scalar('select 1') === 1;
        })->everyMinute();
        $task->run($this->application);
        Guard::check($seen && $this->queues->connection()->size() === 0, 'scheduler');

        $adminPanelRegistered = $this->panels?->find('admin') instanceof Panel;

        if (Fpm::isAvailable()) {
            $result = Fpm::current($intent->location, $this->events, fn (Fpm $fpm): array => $this->probe(
                static function (string $path, array $fields, ?string $host) use ($fpm): array {
                    /** @var array<string, scalar> $fields */
                    return $fpm->request($path, $fields, $host);
                },
                $intent,
                $publication,
                $adminPanelRegistered,
            ));
        } else {
            Guard::check(! $this->application->environment('production') || $intent->testOnly, 'fpm_unavailable');
            $domain = $intent->receipt->domain;
            $savedContext = $this->holder->current();
            try {
                $result = $this->probe(
                    function (string $path, array $fields, ?string $host) use ($domain): array {
                        $this->holder->reset();
                        $this->application->forgetScopedInstances();
                        $method = $fields !== [] ? 'POST' : 'GET';
                        $targetHost = $host ?? $domain;
                        $request = Request::create('https://'.$targetHost.$path, $method, $fields, server: [
                            'HTTP_HOST' => $targetHost,
                            'SERVER_NAME' => $domain,
                            'HTTPS' => 'on',
                            'REMOTE_ADDR' => '127.0.0.1',
                        ]);
                        $response = $this->kernel->handle($request);
                        $headers = [];
                        foreach ($response->headers->all() as $name => $values) {
                            $headers[strtolower((string) $name)] = implode(', ', $values);
                        }
                        $content = $response->getContent();
                        $this->kernel->terminate($request, $response);

                        return [$response->getStatusCode(), is_string($content) ? $content : '', $headers];
                    },
                    $intent,
                    $publication,
                    $adminPanelRegistered,
                );
            } finally {
                $this->holder->restore($savedContext);
            }
        }
        $plan->boundary('after.probe');

        return $result;
    }

    /**
     * @param  Closure(string, array<string, scalar>, ?string): array{0: int, 1: string, 2: array<string, string>}  $request
     * @return array<string, mixed>
     */
    private function probe(Closure $request, InstallIntent $intent, PublishedHome $publication, bool $adminPanelRegistered): array
    {
        [$status, $html, $headers] = $request('/', [], null);
        Guard::check($status === 200 && ($headers['x-release'] ?? '') === $intent->state->desiredRelease
            && str_contains($html, '<title>Главная</title>') && str_contains($html, 'Добро пожаловать'), 'public_http_'.$status);
        [$status, $json] = $request('/api/v1/page?path=%2F', [], null);
        $page = json_decode($json, true);
        Guard::check($status === 200 && is_array($page) && ($page['generation'] ?? null) === 'r'.$publication->generation
            && $page['pageId'] === $publication->node && $page['revision'] === 'r'.$publication->revision
            && $page['canonical'] === 'https://'.$intent->receipt->domain.'/', 'page_http_'.$status);
        foreach ($this->contributors as $contributor) {
            if (($probe = $contributor->probeExpectation()) !== null) {
                [$status, $body] = $request($probe->path, [], null);
                Guard::check($status === 200 && str_contains($body, $probe->contains), $probe->errorCode.'_'.$status);
            }
        }

        $panelHash = null;
        if ($adminPanelRegistered) {
            [$status, $login] = $request('/admin/login', [], null);
            Guard::check($status === 200 && str_contains($login, 'type="password"') && str_contains($login, '<form'), 'login_http_'.$status);
            [$status,, $headers] = $request('/admin', [], null);
            Guard::check($status === 302 && str_contains($headers['location'] ?? '', '/admin/login'), 'panel_http_'.$status);
            $panelHash = hash('sha256', $login);
        }

        [$status, $closed] = $request('/install', [], null);
        Guard::check($status === 403 && ! str_contains($closed, '<form'), 'install_http_'.$status);
        [$status] = $request($adminPanelRegistered ? '/admin/login' : '/', [], 'foreign.invalid');
        Guard::check(in_array($status, [404, 421], true), 'foreign_http_'.$status);

        return ['release' => $intent->state->desiredRelease, 'generation' => $page['generation'], 'page' => hash('sha256', $html), 'panel' => $panelHash];
    }
}
