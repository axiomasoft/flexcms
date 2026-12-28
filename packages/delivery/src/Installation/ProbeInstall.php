<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Installation;

use Dom\HTMLDocument;
use FlexCMS\Delivery\Bootstrap\Preflight;
use FlexCMS\Delivery\Installation\Contracts\InstallStepContributor;
use FlexCMS\Delivery\Installation\InstallFailure as Guard;
use FlexCMS\Sites\Capabilities\SiteCapabilities;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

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
        $cli['sapi'] = 'fpm-fcgi';
        Fpm::run($plan, $root, function (Fpm $fpm) use ($cli): void {
            [$status, $json] = $fpm->request('/_environment');
            Guard::check($status === 200 && json_decode($json, true) === $cli, 'fpm_environment');
        });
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
        $result = Fpm::current($intent->location, function (Fpm $fpm) use ($intent, $publication): array {
            [$status, $html, $headers] = $fpm->request('/');
            Guard::check($status === 200 && ($headers['x-release'] ?? '') === $intent->state->desiredRelease
                && str_contains($html, '<title>Главная</title>') && str_contains($html, 'Добро пожаловать'), 'public_http_'.$status);
            [$status, $json] = $fpm->request('/api/v1/page?path=%2F');
            $page = json_decode($json, true);
            $nodeId = is_string($publication['node'] ?? null) || is_int($publication['node'] ?? null) ? (string) $publication['node'] : '';
            $generation = is_string($publication['generation'] ?? null) || is_int($publication['generation'] ?? null) ? (string) $publication['generation'] : '';
            $revision = is_string($publication['revision'] ?? null) || is_int($publication['revision'] ?? null) ? (string) $publication['revision'] : '';
            Guard::check($status === 200 && is_array($page) && ($page['generation'] ?? null) === 'g'.$generation
                && $page['pageId'] === $publication['node'] && $page['revision'] === 'r'.$revision
                && $page['canonical'] === 'https://'.$intent->receipt->domain.'/', 'page_http_'.$status);
            foreach (app()->tagged(InstallStepContributor::class) as $contributor) {
                if ($contributor instanceof InstallStepContributor && ($probe = $contributor->probeExpectation()) !== null) {
                    [$status, $body] = $fpm->request($probe['path']);
                    Guard::check($status === 200 && str_contains($body, $probe['contains']), $probe['errorCode'].'_'.$status);
                }
            }
            [$status, $login] = $fpm->request('/admin/login');
            Guard::check($status === 200 && str_contains($login, 'name="login_key"')
                && str_contains($login, 'type="password"'), 'login_http_'.$status);
            $doc = HTMLDocument::createFromString($login, LIBXML_NOERROR);
            $token = $doc->querySelector('form[action="/admin/login"] input[name="_token"]')?->getAttribute('value');
            Guard::check(is_string($token) && $token !== '', 'login_form');
            [$status,, $headers] = $fpm->request('/admin/login', ['_token' => $token,
                'login_key' => is_string($intent->config['adminEmail'] ?? null) ? $intent->config['adminEmail'] : '', 'password' => $intent->password]);
            Guard::check($status === 302 && ($headers['location'] ?? '') === 'https://'.$intent->receipt->domain.'/admin', 'credentials_http_'.$status);
            [$status, $panel] = $fpm->request('/admin');
            $hasCommerce = app()->bound(SiteCapabilities::class) && app(SiteCapabilities::class)->has('commerce');
            Guard::check($status === 200 && str_contains($panel, '<h1>Sites</h1>')
                && str_contains($panel, 'data-page="'.$nodeId.'"')
                && str_contains($panel, 'data-active-path')
                && str_contains($panel, 'href="/admin/orders"') === $hasCommerce, 'panel_http_'.$status);
            [$status, $closed] = $fpm->request('/install');
            Guard::check($status === 403 && ! str_contains($closed, '<form'), 'install_http_'.$status);
            [$status] = $fpm->request('/admin/login', [], 'foreign.invalid');
            Guard::check($status === 404, 'foreign_http_'.$status);

            return ['release' => $intent->state->desiredRelease, 'generation' => $page['generation'], 'page' => hash('sha256', $html), 'panel' => hash('sha256', $panel)];
        });
        $plan->boundary('after.probe');

        return $result;
    }
}
