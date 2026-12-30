<?php

declare(strict_types=1);

namespace FlexCMS\Release;

use FlexCMS\Extensions\ExtensionsServiceProvider;
use FlexCMS\Panels\PanelsServiceProvider;
use FlexCMS\Release\Support\ProfileBootPlan;

require_once __DIR__.'/CompileProfile.php';

final readonly class BootCapture
{
    /**
     * @param  array<string, mixed>  $facts
     */
    public function __construct(public array $facts) {}
}

final readonly class BootDiff
{
    /**
     * @param  list<string>  $errors
     */
    public function __construct(public array $errors) {}
}

final class InspectBoot
{
    public function handle(ProfileBootPlan $plan, BootCapture $actual): BootDiff
    {
        $facts = $actual->facts;
        $expected = readJson(__DIR__.'/../../config/platform/boot.json');
        $framework = array_values(array_filter(asArray($expected['framework'] ?? null, 'missing framework boot list'), 'is_string'));
        $loaded = array_values(array_filter([...$framework, ...$plan->providers()], 'is_string'));
        $errors = [];
        $schema = asArray($expected[$plan->profile === 'store' ? 'store' : 'cms'] ?? null, 'missing schema boot list');
        /** @var list<array{0: string, 1: string, 2: bool}> $registrations */
        $registrations = asArray($facts['registrations'] ?? null, 'missing registrations');
        if ($plan->release !== []) {
            $optional = is_array($plan->release['optionalProviders'] ?? null) ? array_values(array_filter($plan->release['optionalProviders'], 'is_string')) : [];
            $releaseProviders = is_array($plan->release['providers'] ?? null) ? array_values(array_filter($plan->release['providers'], 'is_string')) : [];
            $host = [...$releaseProviders, ...$optional, ExtensionsServiceProvider::class];
            array_push($loaded, ...$host);
            foreach (array_keys($plan->schemaModules) as $owner) {
                $schema[] = $owner.':tenant';
            }
            sort($schema, SORT_STRING);
            // Check the additional registrations separately and keep the pinned framework trace intact.
            $extra = array_filter($registrations, static fn (array $row): bool => in_array($row[1], $host, true));
            if (array_values($extra) !== array_map(static fn (mixed $class): array => [PanelsServiceProvider::class, $class, false], $host)) {
                $errors[] = 'host registration trace drift';
            }
            $registrations = array_values(array_diff_key($registrations, $extra));
        }
        sort($loaded);
        $actualLoaded = array_values(array_filter(asArray($facts['loaded'] ?? null, 'missing loaded providers'), 'is_string'));
        foreach (array_diff($loaded, $actualLoaded) as $class) {
            $errors[] = 'missing '.$class;
        }
        foreach (array_diff($actualLoaded, $loaded) as $class) {
            $byRaw = array_column(asArray($facts['registrations'] ?? [], 'missing registrations'), 0, 1)[$class] ?? '?';
            $by = is_scalar($byRaw) ? (string) $byRaw : '?';
            $errors[] = "unexpected $class by $by";
        }
        $modules = array_keys($plan->modules());
        $expectedPlugins = asArray($expected['plugins'] ?? null, 'missing expected plugins');
        if ($plan->profile === 'store' && isset($expected['storePlugins']) && is_array($expected['storePlugins'])) {
            $expectedPlugins = $expected['storePlugins'];
        }
        if ($plan->release !== []) {
            $releasePlugins = is_array($expected['releasePlugins'] ?? null) ? $expected['releasePlugins'] : [];
            $expectedPlugins += $releasePlugins;
        }
        foreach ([
            'profile' => $plan->profile, 'modules' => $modules, 'discovery' => $modules,
            'allowed' => false, 'gate' => $expected['gate'] ?? null, 'lifecycle' => $expected['lifecycle'] ?? null,
            'plugins' => $expectedPlugins, 'deferred' => [],
            'schema' => $schema,
        ] as $key => $value) {
            if (($facts[$key] ?? null) !== $value) {
                $errors[] = "unexpected $key";
            }
        }
        $trace = $plan->profile === 'store' ? 'storeTrace' : 'cmsTrace';
        if (hash('sha256', json_encode($registrations, JSON_THROW_ON_ERROR)) !== ($expected[$trace] ?? null)) {
            $errors[] = 'registration trace drift';
        }
        if (hash('sha256', json_encode($facts['bootDeferred'] ?? null, JSON_THROW_ON_ERROR)) !== ($expected['bootDeferred'] ?? null)) {
            $errors[] = 'unexpected deferred services';
        }
        $keys = $facts['configKeys'] ?? null;
        $commerce = $plan->profile === 'store' ? [
            'commerz', 'commerz-catalog', 'commerz-inventory', 'commerz-pricing',
            'commerz-sales', 'commerz-shipping', 'storefront',
        ] : [];
        $strKeys = is_array($keys) ? array_values(array_filter($keys, 'is_string')) : [];
        $matched = is_array($keys) ? preg_grep('/^commerz\b|^storefront$/i', $strKeys) : false;
        if (! is_array($keys) || count($strKeys) !== count($keys)
            || array_diff(['corex', 'corex-access', 'packman', 'modules'], $strKeys) !== []
            || ! is_array($matched) || array_values($matched) !== $commerce) {
            $errors[] = 'unexpected configKeys';
        }
        unset($facts['configKeys']);
        if ($plan->profile !== 'store' && preg_match('~commerz|storefront~i', json_encode($facts, JSON_THROW_ON_ERROR)) === 1) {
            $errors[] = 'commerce outside store';
        }

        return new BootDiff($errors);
    }
}
