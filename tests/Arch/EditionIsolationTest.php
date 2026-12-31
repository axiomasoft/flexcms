<?php

declare(strict_types=1);

namespace Tests\Arch;

use PHPUnit\Framework\TestCase;

final class EditionIsolationTest extends TestCase
{
    /** @var list<string> */
    private const array FORBIDDEN_SAAS_TENANCY = [
        'flexcms/tenancy',
        'axiomasoft/tenant-laravel',
        'axiomasoft/tenant-panels',
        'axiomasoft/tenant-postgres',
        'firebase/php-jwt',
    ];

    /** @var list<string> */
    private const array FORBIDDEN_DEV_PACKAGES = [
        'phpunit/phpunit',
        'phpstan/phpstan',
        'phpstan/phpstan-strict-rules',
        'larastan/larastan',
        'rector/rector',
        'laravel/pint',
        'axiomasoft/packman-devtools',
        'axiomasoft/packman-testkit',
        'brianium/paratest',
        'phpbench/phpbench',
        'shipmonk/composer-dependency-analyser',
    ];

    public function test_cms_and_agency_editions_satisfy_k01_isolation_and_store_editions_extracted(): void
    {
        $root = dirname(__DIR__, 2);
        self::assertDirectoryDoesNotExist($root.'/editions/store');
        self::assertDirectoryDoesNotExist($root.'/editions/store-enterprise');

        $locks = self::readJson($root.'/config/platform/locks.json');

        foreach (['cms', 'agency'] as $edition) {
            $dir = $root.'/editions/'.$edition;
            self::assertFileExists($dir.'/composer.json');
            self::assertFileExists($dir.'/composer.lock');
            self::assertFileExists($dir.'/edition.json');

            $expectedSha = $locks[$edition] ?? null;
            self::assertIsString($expectedSha);
            self::assertSame($expectedSha, hash_file('sha256', $dir.'/composer.lock'), "Lockfile SHA drift for {$edition}");

            $composer = self::readJson($dir.'/composer.json');
            $lock = self::readJson($dir.'/composer.lock');
            $meta = self::readJson($dir.'/edition.json');

            $violations = self::validateEdition($edition, $composer, $lock, $meta);
            self::assertSame([], $violations, "Edition isolation violations in {$edition}: ".implode('; ', $violations));
        }
    }

    public function test_platform_core_edition_lock_is_deterministic_mit_only_and_cms_free(): void
    {
        $root = dirname(__DIR__, 2);
        $dir = $root.'/editions/platform-core';
        self::assertFileExists($dir.'/composer.json');
        self::assertFileExists($dir.'/composer.lock');
        self::assertFileExists($dir.'/edition.json');

        $locks = self::readJson($root.'/config/platform/locks.json');
        $expectedSha = $locks['platform-core'] ?? null;
        self::assertIsString($expectedSha);
        self::assertSame($expectedSha, hash_file('sha256', $dir.'/composer.lock'), 'Lockfile SHA drift for platform-core');

        $composer = self::readJson($dir.'/composer.json');
        $lock = self::readJson($dir.'/composer.lock');
        $meta = self::readJson($dir.'/edition.json');

        self::assertSame('flexcms/platform-core', $composer['name'] ?? null);
        self::assertSame('MIT', $composer['license'] ?? null);
        self::assertSame('platform-core', $meta['edition'] ?? null);
        self::assertFalse($meta['commerce'] ?? null);
        self::assertFalse($meta['tenancy'] ?? null);
        self::assertFalse($meta['chat'] ?? null);

        $forbiddenCms = [
            'flexcms/site',
            'flexcms/content',
            'flexcms/publication',
            'flexcms/blocks',
            'flexcms/render',
            'flexcms/media',
            'flexcms/seo',
            'flexcms/chat',
            'flexcms/forms',
            'flexcms/bundle',
            'flexcms/migrate',
            'flexcms/tenancy',
            'axiomasoft/tenant-postgres',
            'axiomasoft/tenant-panels',
            'firebase/php-jwt',
        ];

        $packages = is_array($lock['packages'] ?? null) ? $lock['packages'] : [];
        self::assertNotEmpty($packages);

        $violations = [];
        foreach ($packages as $entry) {
            if (! is_array($entry) || ! is_string($entry['name'] ?? null)) {
                continue;
            }
            $name = $entry['name'];
            if (str_starts_with($name, 'examples/')) {
                $violations[] = "examples package leaked: {$name}";
            }
            if (in_array($name, self::FORBIDDEN_DEV_PACKAGES, true)) {
                $violations[] = "dev package in prod: {$name}";
            }
            if (str_starts_with($name, 'axiomasoft/commerz')
                || str_starts_with($name, 'flexstore/')
                || str_starts_with($name, 'axiomasoft/chatom')
                || str_starts_with($name, 'flexchat/')) {
                $violations[] = "unexpected extracted/chat package in platform-core: {$name}";
            }
            if (in_array($name, $forbiddenCms, true)) {
                $violations[] = "forbidden cms/tenancy package in platform-core: {$name}";
            }
            if (str_starts_with($name, 'flexcms/') || str_starts_with($name, 'axiomasoft/')) {
                $license = $entry['license'] ?? null;
                if ($license !== ['MIT']) {
                    $violations[] = "non-MIT license for {$name} in platform-core";
                }
            }
        }

        self::assertSame([], $violations, 'platform-core isolation violations: '.implode('; ', $violations));
    }

    public function test_negative_controls_reject_commerce_tenancy_migrate_examples_and_dev_leaks(): void
    {
        $baseComposer = [
            'name' => 'flexcms/cms',
            'require' => ['php' => '>=8.5 <8.7', 'axiomasoft/tenant' => '1.0.0'],
        ];
        $baseLock = ['packages' => [['name' => 'axiomasoft/tenant']]];
        $baseMeta = ['edition' => 'cms', 'commerce' => false, 'tenancy' => false, 'packages' => ['flexcms/site', 'flexcms/bundle']];

        // 1. axiomasoft/commerz in cms
        $c1 = $baseComposer;
        $c1['require']['axiomasoft/commerz'] = '0.1.20261226';
        self::assertNotEmpty(self::validateEdition('cms', $c1, $baseLock, $baseMeta));

        // 2. flexcms/tenancy in cms
        $l2 = ['packages' => [['name' => 'flexcms/tenancy']]];
        self::assertNotEmpty(self::validateEdition('cms', $baseComposer, $l2, $baseMeta));

        // 3. examples/* in edition.json
        $m3 = $baseMeta;
        $m3['packages'][] = 'examples/store-demo';
        self::assertNotEmpty(self::validateEdition('cms', $baseComposer, $baseLock, $m3));

        // 4. phpunit/phpunit in prod lock packages
        $l4 = ['packages' => [['name' => 'phpunit/phpunit']]];
        self::assertNotEmpty(self::validateEdition('cms', $baseComposer, $l4, $baseMeta));

        // 5. axiomasoft/tenant-postgres in cms
        $l5 = ['packages' => [['name' => 'axiomasoft/tenant-postgres']]];
        self::assertNotEmpty(self::validateEdition('cms', $baseComposer, $l5, $baseMeta));

        // 6. flexcms/migrate in cms
        $m6 = $baseMeta;
        $m6['packages'][] = 'flexcms/migrate';
        self::assertNotEmpty(self::validateEdition('cms', $baseComposer, $baseLock, $m6));
    }

    /**
     * @param  array<mixed>  $composer
     * @param  array<mixed>  $lock
     * @param  array<mixed>  $meta
     * @return list<string>
     */
    private static function validateEdition(string $edition, array $composer, array $lock, array $meta): array
    {
        $violations = [];
        if (($composer['name'] ?? null) !== 'flexcms/'.$edition) {
            $violations[] = 'unexpected composer.name';
        }
        if (($meta['edition'] ?? null) !== $edition) {
            $violations[] = 'unexpected edition.json edition';
        }

        $reqNames = is_array($composer['require'] ?? null) ? array_keys($composer['require']) : [];
        $lockPackages = is_array($lock['packages'] ?? null) ? $lock['packages'] : [];
        $lockNames = [];
        foreach ($lockPackages as $entry) {
            if (is_array($entry) && is_string($entry['name'] ?? null)) {
                $lockNames[] = $entry['name'];
            }
        }
        $metaPackages = is_array($meta['packages'] ?? null) ? $meta['packages'] : [];
        $all = array_values(array_unique(array_merge(
            array_filter($reqNames, 'is_string'),
            $lockNames,
            array_filter($metaPackages, 'is_string'),
        )));

        foreach ($all as $name) {
            if (str_starts_with($name, 'examples/')) {
                $violations[] = "examples package leaked: {$name}";
            }
            if (in_array($name, self::FORBIDDEN_DEV_PACKAGES, true)) {
                $violations[] = "dev package in prod: {$name}";
            }
            if (in_array($name, self::FORBIDDEN_SAAS_TENANCY, true)) {
                $violations[] = "SaaS tenancy package leaked: {$name}";
            }
        }

        $allMap = array_fill_keys($all, true);

        if ($edition === 'cms' || $edition === 'agency') {
            foreach ($all as $name) {
                if (str_starts_with($name, 'axiomasoft/commerz')
                    || str_starts_with($name, 'flexstore/')
                    || str_starts_with($name, 'axiomasoft/chatom')
                    || str_starts_with($name, 'flexchat/')
                    || $name === 'flexcms/migrate') {
                    $violations[] = "unexpected package in {$edition}: {$name}";
                }
            }
            if (! isset($allMap['flexcms/bundle'])) {
                $violations[] = "{$edition} missing flexcms/bundle";
            }
            if ($edition === 'agency' && ! isset($allMap['symfony/yaml'])) {
                $violations[] = 'agency missing symfony/yaml';
            }
        }

        return $violations;
    }

    /** @return array<mixed> */
    private static function readJson(string $path): array
    {
        $raw = file_get_contents($path);
        self::assertIsString($raw, "Unreadable JSON: {$path}");
        $data = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($data);

        return $data;
    }
}
