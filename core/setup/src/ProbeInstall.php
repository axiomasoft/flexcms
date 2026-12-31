<?php

declare(strict_types=1);

namespace Flex\Setup;

use Closure;
use Dom\HTMLDocument;
use Flex\Bootstrapper\Preflight;
use Flex\Foundation\Context\ContextStateHolder;
use Flex\Setup\Contracts\SetupStepContributor;
use Flex\Setup\Contracts\SiteDirectoryPort;
use Flex\Setup\InstallFailure as Guard;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Packman\Panels\Contracts\Registry\PanelRegistry;

final class ProbeInstall
{
    /** @return array<string, mixed> */
    public static function environment(string $root): array
    {
        $extensions = [...Preflight::BASE_EXTENSIONS, ...Preflight::PROFILE_EXTENSIONS];
        Guard::check(array_all($extensions, static fn (string $name): bool => extension_loaded($name)), 'missing_extensions');

        return ['php' => PHP_VERSION, 'plan' => hash_file('sha256', $root.'/bootstrap/plan.json'),
            'public' => realpath($root.'/public'), 'extensions' => $extensions, 'sapi' => PHP_SAPI];
    }

    public function preflight(InstallPlan $plan): void
    {
        $root = base_path();
        $cli = self::environment($root);
        if (Fpm::isAvailable()) {
            $cli['sapi'] = 'fpm-fcgi';
            Fpm::run($plan, $root, function (Fpm $fpm) use ($cli): void {
                [$status, $json] = $fpm->request('/_environment');
                Guard::check($status === 200 && json_decode($json, true) === $cli, 'fpm_environment');
            });

            return;
        }

        Guard::check(! app()->environment('production') || $plan->intent->testOnly, 'fpm_unavailable');
        $actual = self::environment($root);
        Guard::check($actual === $cli, 'fpm_environment');
    }

    /**
     * @param  array<string, mixed>  $publication
     * @return array<string, mixed>
     */
    public function check(InstallPlan $plan, array $publication): array
    {
        $intent = $plan->intent;
        $current = $intent->location->currentLink;
        $plan->boundary('before.current');
        if (! is_link($current)) {
            Guard::check(! file_exists($current) && @symlink(base_path(), $current), 'current_switch');
        }
        Guard::check(readlink($current) === base_path() && realpath($current.'/public') === public_path(), 'current_mismatch');
        $plan->boundary('after.current');
        $plan->boundary('before.probe');
        $seen = false;
        $task = app(Schedule::class)->call(function () use (&$seen): void {
            $seen = DB::scalar('select 1') === 1;
        })->everyMinute();
        $task->run(app());
        Guard::check($seen && Queue::size() === 0, 'scheduler');

        $adminPanelRegistered = app()->bound(PanelRegistry::class)
            && app(PanelRegistry::class)->find('admin') !== null;

        if (Fpm::isAvailable()) {
            $result = Fpm::current($intent->location, fn (Fpm $fpm): array => $this->probe(
                static function (string $path, array $fields, ?string $host) use ($fpm): array {
                    /** @var array<string, scalar> $fields */
                    return $fpm->request($path, $fields, $host);
                },
                $intent,
                $publication,
                $adminPanelRegistered,
            ));
        } else {
            Guard::check(! app()->environment('production') || $intent->testOnly, 'fpm_unavailable');
            $domain = $intent->receipt->domain;
            $kernel = app(HttpKernel::class);
            $holder = app()->bound(ContextStateHolder::class) ? app(ContextStateHolder::class) : null;
            $savedContext = $holder?->current();
            $result = $this->probe(
                static function (string $path, array $fields, ?string $host) use ($kernel, $domain, $holder): array {
                    $holder?->reset();
                    app()->forgetScopedInstances();
                    $method = $fields !== [] ? 'POST' : 'GET';
                    $targetHost = $host ?? $domain;
                    $request = Request::create('https://'.$targetHost.$path, $method, $fields, server: [
                        'HTTP_HOST' => $targetHost,
                        'SERVER_NAME' => $domain,
                        'HTTPS' => 'on',
                        'REMOTE_ADDR' => '127.0.0.1',
                    ]);
                    $response = $kernel->handle($request);
                    $headers = [];
                    foreach ($response->headers->all() as $name => $values) {
                        $headers[strtolower((string) $name)] = implode(', ', $values);
                    }
                    $content = $response->getContent();
                    $kernel->terminate($request, $response);

                    return [$response->getStatusCode(), is_string($content) ? $content : '', $headers];
                },
                $intent,
                $publication,
                $adminPanelRegistered,
            );
            if ($holder !== null && $savedContext !== null) {
                $holder->restore($savedContext);
            }
        }
        $plan->boundary('after.probe');

        return $result;
    }

    /**
     * @param  Closure(string, array<string, scalar>, ?string): array{0: int, 1: string, 2: array<string, string>}  $request
     * @param  array<string, mixed>  $publication
     * @return array<string, mixed>
     */
    private function probe(Closure $request, InstallIntent $intent, array $publication, bool $adminPanelRegistered): array
    {
        [$status, $html, $headers] = $request('/', [], null);
        Guard::check($status === 200 && ($headers['x-release'] ?? '') === $intent->state->desiredRelease
            && str_contains($html, '<title>Главная</title>') && str_contains($html, 'Добро пожаловать'), 'public_http_'.$status);
        [$status, $json] = $request('/api/v1/page?path=%2F', [], null);
        $page = json_decode($json, true);
        $nodeId = is_string($publication['node'] ?? null) || is_int($publication['node'] ?? null) ? (string) $publication['node'] : '';
        $generation = is_string($publication['generation'] ?? null) || is_int($publication['generation'] ?? null) ? (string) $publication['generation'] : '';
        $revision = is_string($publication['revision'] ?? null) || is_int($publication['revision'] ?? null) ? (string) $publication['revision'] : '';
        Guard::check($status === 200 && is_array($page) && ($page['generation'] ?? null) === 'r'.$generation
            && $page['pageId'] === $publication['node'] && $page['revision'] === 'r'.$revision
            && $page['canonical'] === 'https://'.$intent->receipt->domain.'/', 'page_http_'.$status);
        foreach (app()->tagged(SetupStepContributor::class) as $contributor) {
            if ($contributor instanceof SetupStepContributor && ($probe = $contributor->probeExpectation()) !== null) {
                [$status, $body] = $request($probe['path'], [], null);
                Guard::check($status === 200 && str_contains($body, $probe['contains']), $probe['errorCode'].'_'.$status);
            }
        }

        $panelHash = 'deferred_r12';
        if ($adminPanelRegistered) {
            [$status, $login] = $request('/admin/login', [], null);
            Guard::check($status === 200 && str_contains($login, 'name="login_key"')
                && str_contains($login, 'type="password"'), 'login_http_'.$status);
            $doc = HTMLDocument::createFromString($login, LIBXML_NOERROR);
            $token = $doc->querySelector('form[action="/admin/login"] input[name="_token"]')?->getAttribute('value');
            Guard::check(is_string($token) && $token !== '', 'login_form');
            [$status,, $headers] = $request('/admin/login', ['_token' => $token,
                'login_key' => is_string($intent->config['adminEmail'] ?? null) ? $intent->config['adminEmail'] : '', 'password' => $intent->password], null);
            Guard::check($status === 302 && ($headers['location'] ?? '') === 'https://'.$intent->receipt->domain.'/admin', 'credentials_http_'.$status);
            [$status, $panel] = $request('/admin', [], null);
            $hasCommerce = app()->bound(SiteDirectoryPort::class) && app(SiteDirectoryPort::class)->hasCapability('commerce');
            Guard::check($status === 200 && str_contains($panel, '<h1>Sites</h1>')
                && str_contains($panel, 'data-page="'.$nodeId.'"')
                && str_contains($panel, 'data-active-path')
                && str_contains($panel, 'href="/admin/orders"') === $hasCommerce, 'panel_http_'.$status);
            $panelHash = hash('sha256', $panel);
        }

        [$status, $closed] = $request('/install', [], null);
        Guard::check($status === 403 && ! str_contains($closed, '<form'), 'install_http_'.$status);
        [$status] = $request($adminPanelRegistered ? '/admin/login' : '/', [], 'foreign.invalid');
        Guard::check(in_array($status, [404, 421], true), 'foreign_http_'.$status);

        return ['release' => $intent->state->desiredRelease, 'generation' => $page['generation'], 'page' => hash('sha256', $html), 'panel' => $panelHash];
    }
}
