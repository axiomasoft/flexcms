<?php

declare(strict_types=1);

namespace FlexCMS\Release;

use Commerz\Sales\Checkout\Contracts\Checkout;
use Illuminate\Foundation\Support\Providers\AuthServiceProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

require_once __DIR__.'/../InspectBoot.php';

final class ProfileCompositionTest extends TestCase
{
    private ?ProfileInput $input = null;

    private function input(): ProfileInput
    {
        if (! $this->input instanceof ProfileInput) {
            throw new RuntimeException('test input not initialized');
        }

        return $this->input;
    }

    protected function setUp(): void
    {
        $workspace = (new ReadWorkspace)->read('/repo/config/platform/workspace.json');
        $profile = getenv('PROFILE');
        $cwd = getcwd();
        self::assertIsString($profile);
        self::assertIsString($cwd);
        $this->input = new ProfileInput($profile, $cwd, $workspace);
    }

    /**
     * @param  array<string, string|false>  $env
     * @return array<string, mixed>
     */
    private function probe(array $env = [], string $script = 'probe'): array
    {
        $cwd = getcwd();
        $process = new Process([PHP_BINARY, dirname(__DIR__)."/$script.php"], $cwd !== false ? $cwd : null, $env);
        $process->mustRun();
        $decoded = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    public function test_real_boot_and_schema(): void
    {
        $input = $this->input();
        $plan = (new CompileProfile)->handle($input);
        $actual = $this->probe();
        self::assertSame([], (new InspectBoot)->handle($plan, new BootCapture($actual))->errors);
        self::assertSame(['flexcms/dam', 'flexcms/'.$input->profile], $actual['modules']);
        self::assertSame($input->profile === 'store', isset($plan->writers['price']));
        self::assertSame($input->profile === 'studio', class_exists(Yaml::class));
        self::assertSame($input->profile === 'store', interface_exists(Checkout::class));
    }

    public function test_discovery_changes_actual_load_without_lock_drift(): void
    {
        $plan = (new CompileProfile)->handle($this->input());
        $normal = $this->probe();
        $extra = AuthServiceProvider::class;
        $tmp = sys_get_temp_dir().'/t01-'.bin2hex(random_bytes(6));
        mkdir($tmp);
        $packages = "$tmp/packages.php";
        $services = "$tmp/services.php";
        try {
            file_put_contents($packages, '<?php return '.var_export(['probe' => ['providers' => [$extra]]], true).';');
            $changed = $this->probe(['APP_PACKAGES_CACHE' => $packages, 'APP_SERVICES_CACHE' => $services]);
            $diff = (new InspectBoot)->handle($plan, new BootCapture($changed));
            self::assertSame($plan->lock, hash_file('sha256', 'composer.lock'));
            $normalLoaded = asArray($normal['loaded'] ?? null);
            $expected = [...$normalLoaded, $extra];
            sort($expected);
            self::assertSame($expected, $changed['loaded']);
            self::assertStringContainsString("unexpected $extra", implode(' ', $diff->errors));
            file_put_contents('reports/discovery.json', json_encode([
                'lock' => $plan->lock, 'normal' => $normalLoaded, 'changed' => $changed['loaded'], 'diff' => $diff->errors,
            ], JSON_PRETTY_PRINT));
            self::assertSame($normal, $this->probe());
        } finally {
            $files = glob("$tmp/*");
            foreach ($files !== false ? $files : [] as $file) {
                unlink($file);
            }
            rmdir($tmp);
        }
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function storeCaches(): iterable
    {
        yield 'full Store cache' => ['full'];
        yield 'without storefront' => ['commerz'];
        yield 'storefront alone' => ['storefront'];
    }

    #[DataProvider('storeCaches')]
    public function test_direct_boot_with_store_cache(string $variant): void
    {
        $configPath = '/store-cache/config.php';
        self::assertFileExists($configPath);
        $loadConfig = static function (string $path): mixed {
            return require $path;
        };
        $config = $loadConfig($configPath);
        self::assertIsArray($config);
        self::assertArrayHasKey('storefront', $config);
        self::assertArrayHasKey('commerz-sales', $config);
        if ($variant === 'commerz') {
            unset($config['storefront']);
        } elseif ($variant === 'storefront') {
            $config = array_filter($config, static fn (mixed $key): bool => ! is_string($key) || preg_match('/^commerz\b/i', $key) !== 1, ARRAY_FILTER_USE_KEY);
        }
        $cache = tempnam(sys_get_temp_dir(), 'config-');
        self::assertIsString($cache);
        try {
            file_put_contents($cache, '<?php return '.var_export($config, true).';');
            $cwd = getcwd();
            $boot = new Process([PHP_BINARY, '-r', <<<'PHP'
                require 'vendor/autoload.php';
                try {
                    $app = require 'bootstrap/app.php';
                    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
                    echo $app->configurationIsCached() ? 'cached' : 'cold';
                } catch (RuntimeException $error) {
                    fwrite(STDERR, $error->getMessage());
                    exit(1);
                }
                PHP], $cwd !== false ? $cwd : null, ['APP_CONFIG_CACHE' => $cache]);
            $boot->run();
            if ($this->input()->profile === 'store') {
                self::assertSame(0, $boot->getExitCode(), $boot->getErrorOutput());
                self::assertSame('cached', $boot->getOutput());
            } else {
                self::assertSame(1, $boot->getExitCode(), $boot->getOutput());
                self::assertStringContainsString('foreign Store config', $boot->getErrorOutput());
            }
        } finally {
            unlink($cache);
        }
    }

    /**
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function extraFiles(): iterable
    {
        yield 'extra PHP' => ['file', 'unexpected file flexcms/foundation/src/Extra.php'];
        yield 'unlisted package' => ['directory', 'unexpected package other/extra'];
        yield 'symlink' => ['link', 'symlink flexcms/foundation/src/link'];
        yield 'missing file' => ['missing', 'missing file flexcms/foundation/LICENSE'];
    }

    #[DataProvider('extraFiles')]
    public function test_reject_unlisted_files(string $case, string $reason): void
    {
        $root = getcwd().'/.tree-'.bin2hex(random_bytes(6));
        mkdir($root);
        $marker = bin2hex(random_bytes(16));
        file_put_contents("$root/.disposable", $marker);
        $dispose = static function (string $token) use ($root): void {
            $saved = is_file("$root/.disposable") ? file_get_contents("$root/.disposable") : false;
            if (realpath($root) !== $root || ! is_string($saved)
                || ! hash_equals($token, $saved)) {
                throw new RuntimeException('disposable tree required', 403);
            }
            (new Process(['rm', '-rf', '--', $root]))->mustRun();
        };
        try {
            $before = scandir($root);
            try {
                $dispose('wrong');
                self::fail('unmarked cleanup');
            } catch (RuntimeException $error) {
                self::assertSame(403, $error->getCode());
                self::assertSame($before, scandir($root));
                self::assertSame($marker, file_get_contents("$root/.disposable"));
            }
            // The immutable vendor mount can be a separate filesystem. Mutate only a private copy.
            (new Process(['cp', '-a', 'composer.json', 'composer.lock', 'vendor', $root]))->mustRun();
            $input = new ProfileInput($this->input()->profile, $root, $this->input()->workspace);
            $compiler = new CompileProfile;
            $compiler->handle($input);
            $package = "$root/vendor/flexcms/foundation";
            match ($case) {
                'file' => file_put_contents("$package/src/Extra.php", '<?php'),
                'directory' => mkdir("$root/vendor/other/extra", 0755, true),
                'link' => symlink('../composer.json', "$package/src/link"),
                'missing' => unlink("$package/LICENSE"),
                default => throw new RuntimeException("unknown case $case"),
            };
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage($reason);
            $compiler->handle($input);
        } finally {
            $dispose($marker);
            self::assertDirectoryDoesNotExist($root);
        }
    }

    /**
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function corruptions(): iterable
    {
        yield 'same version different SHA' => ['sha', 'origin axiomasoft/packman'];
        yield 'path' => ['path', 'invalid package'];
        yield 'path source and local dist' => ['both', 'invalid package psr/log'];
        yield 'path source only' => ['source', 'invalid package psr/log'];
        yield 'local dist only' => ['local', 'invalid dist psr/log'];
        yield 'forged dist shasum' => ['shasum', 'origin axiomasoft/packman'];
        yield 'undefined version' => ['zero', 'invalid package'];
        yield 'cycle' => ['cycle', 'cycle'];
        yield 'CRM' => ['crm', 'excluded'];
        yield 'commerce in CMS' => ['store', 'commerce'];
    }

    #[DataProvider('corruptions')]
    public function test_reject_before_install(string $case, string $reason): void
    {
        $lockData = readJson('/repo/editions/cms/composer.lock');
        /** @var array<string, array<string, mixed>> $packages */
        $packages = array_column(asArray($lockData['packages'] ?? null), null, 'name');
        $root = $this->input()->workspace->roots['cms'];
        $pack = &$packages['axiomasoft/packman'];
        switch ($case) {
            case 'sha':
                $dist = asArray($pack['dist'] ?? []);
                $dist['reference'] = str_repeat('a', 40);
                $pack['dist'] = $dist;
                break;
            case 'path':
                $dist = asArray($pack['dist'] ?? []);
                $dist['type'] = 'path';
                $pack['dist'] = $dist;
                break;
            case 'both':
            case 'source':
                $packages['psr/log']['source'] = ['type' => 'path', 'url' => '../local'];
                if ($case === 'source') {
                    break;
                }
                // Fall through to combine both local inputs.
            case 'local':
                $logDist = asArray($packages['psr/log']['dist'] ?? []);
                $logDist['url'] = 'file:///tmp/local.zip';
                $packages['psr/log']['dist'] = $logDist;
                break;
            case 'shasum':
                $dist = asArray($pack['dist'] ?? []);
                $dist['shasum'] = str_repeat('f', 40);
                $pack['dist'] = $dist;
                break;
            case 'zero':
                $pack['version'] = '0.0.0';
                break;
            case 'cycle':
                $require = asArray($pack['require'] ?? []);
                $require['flexcms/foundation'] = '^2';
                $pack['require'] = $require;
                break;
            case 'crm':
                $pack['name'] = 'products/flex-crm';
                break;
            case 'store':
                $storeLock = readJson('/repo/editions/store/composer.lock');
                $store = array_column(asArray($storeLock['packages'] ?? null), null, 'name');
                $commerz = asArray($store['axiomasoft/commerz'] ?? null);
                $packages['axiomasoft/commerz'] = $commerz;
                $root['axiomasoft/commerz'] = asString($commerz['version'] ?? null);
        }
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($reason);
        ReadWorkspace::validate('cms', $packages, $this->input()->workspace->origins, $root);
    }

    public function test_incomplete_discovery_and_hidden_registration(): void
    {
        $plan = (new CompileProfile)->handle($this->input());
        $facts = $this->probe();
        $facts['discovery'] = [];
        $configKeys = asArray($facts['configKeys'] ?? []);
        $configKeys[] = 'Commerz-extra';
        $facts['configKeys'] = $configKeys;
        $registrations = asArray($facts['registrations'] ?? []);
        $registrations[] = ['unexpected', $plan->providers()[0], true];
        $facts['registrations'] = $registrations;
        $errors = (new InspectBoot)->handle($plan, new BootCapture($facts))->errors;
        self::assertContains('unexpected discovery', $errors);
        self::assertContains('unexpected configKeys', $errors);
        self::assertContains('registration trace drift', $errors);
    }

    public function test_single_writer(): void
    {
        /** @var array<string, string> $owners */
        $owners = (new CompileProfile)->handle($this->input())->writers;
        $this->expectExceptionMessage('two writers media');
        CompileProfile::claim($owners, 'media', 'studio/other');
    }

    public function test_template_and_tagged_activation(): void
    {
        $result = $this->probe([], 'module');
        self::assertSame([false, true, false], $result['gate']);
        self::assertFalse($result['before']);
        self::assertSame('inspectPickup', $result['button']);
        self::assertSame('studio/pickup:tenant', asArray($result['read'] ?? null)['schema'] ?? null);
    }
}
