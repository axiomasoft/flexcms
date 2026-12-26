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

require_once dirname(__DIR__).'/InspectBoot.php';

final class ProfileCompositionTest extends TestCase
{
    private ProfileInput $input;

    protected function setUp(): void
    {
        $workspace = (new ReadWorkspace)->read('/repo/profiles/workspace.json');
        $this->input = new ProfileInput(getenv('PROFILE'), getcwd(), $workspace);
    }

    private function probe(array $env = [], string $script = 'probe'): array
    {
        $process = new Process([PHP_BINARY, dirname(__DIR__)."/$script.php"], getcwd(), $env);
        $process->mustRun();

        return json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    }

    public function test_real_boot_and_schema(): void
    {
        $plan = (new CompileProfile)->handle($this->input);
        $actual = $this->probe();
        self::assertSame([], (new InspectBoot)->handle($plan, new BootCapture($actual))->errors);
        self::assertSame(['axiomasoft/corex-media', 'flexcms/'.$this->input->profile], $actual['modules']);
        self::assertSame($this->input->profile === 'store', isset($plan->writers['price']));
        self::assertSame($this->input->profile === 'studio', class_exists(Yaml::class));
        self::assertSame($this->input->profile === 'store', interface_exists(Checkout::class));
    }

    public function test_discovery_changes_actual_load_without_lock_drift(): void
    {
        $plan = (new CompileProfile)->handle($this->input);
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
            $expected = [...$normal['loaded'], $extra];
            sort($expected);
            self::assertSame($expected, $changed['loaded']);
            self::assertStringContainsString("unexpected $extra", implode(' ', $diff->errors));
            file_put_contents('reports/discovery.json', json_encode([
                'lock' => $plan->lock, 'normal' => $normal['loaded'], 'changed' => $changed['loaded'], 'diff' => $diff->errors,
            ], JSON_PRETTY_PRINT));
            self::assertSame($normal, $this->probe());
        } finally {
            foreach (glob("$tmp/*") as $file) {
                unlink($file);
            }
            rmdir($tmp);
        }
    }

    public static function storeCaches(): iterable
    {
        yield 'full Store cache' => ['full'];
        yield 'without storefront' => ['commerz'];
        yield 'storefront alone' => ['storefront'];
    }

    #[DataProvider('storeCaches')]
    public function test_direct_boot_with_store_cache(string $variant): void
    {
        $config = require '/store-cache/config.php';
        self::assertArrayHasKey('storefront', $config);
        self::assertArrayHasKey('commerz-sales', $config);
        if ($variant === 'commerz') {
            unset($config['storefront']);
        } elseif ($variant === 'storefront') {
            $config = array_filter($config, fn ($key) => ! preg_match('/^commerz\b/i', $key), ARRAY_FILTER_USE_KEY);
        }
        $cache = tempnam(sys_get_temp_dir(), 'config-');
        try {
            file_put_contents($cache, '<?php return '.var_export($config, true).';');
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
                PHP], getcwd(), ['APP_CONFIG_CACHE' => $cache]);
            $boot->run();
            if ($this->input->profile === 'store') {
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

    public static function extraFiles(): iterable
    {
        yield 'extra PHP' => ['file', 'unexpected file axiomasoft/corex/src/Extra.php'];
        yield 'unlisted package' => ['directory', 'unexpected package other/extra'];
        yield 'symlink' => ['link', 'symlink axiomasoft/corex/src/link'];
        yield 'missing file' => ['missing', 'missing file axiomasoft/corex/LICENSE'];
    }

    #[DataProvider('extraFiles')]
    public function test_reject_unlisted_files(string $case, string $reason): void
    {
        $root = getcwd().'/.tree-'.bin2hex(random_bytes(6));
        mkdir($root);
        $marker = bin2hex(random_bytes(16));
        file_put_contents("$root/.disposable", $marker);
        $dispose = static function (string $token) use ($root): void {
            if (realpath($root) !== $root || ! is_file("$root/.disposable")
                || ! hash_equals($token, file_get_contents("$root/.disposable"))) {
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
            $input = new ProfileInput($this->input->profile, $root, $this->input->workspace);
            $compiler = new CompileProfile;
            $compiler->handle($input);
            $package = "$root/vendor/axiomasoft/corex";
            match ($case) {
                'file' => file_put_contents("$package/src/Extra.php", '<?php'),
                'directory' => mkdir("$root/vendor/other/extra", 0755, true),
                'link' => symlink('../composer.json', "$package/src/link"),
                'missing' => unlink("$package/LICENSE"),
            };
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage($reason);
            $compiler->handle($input);
        } finally {
            $dispose($marker);
            self::assertDirectoryDoesNotExist($root);
        }
    }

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
        $packages = array_column(readJson('/repo/profiles/cms/composer.lock')['packages'], null, 'name');
        $root = $this->input->workspace->roots['cms'];
        $pack = &$packages['axiomasoft/packman'];
        switch ($case) {
            case 'sha': $pack['dist']['reference'] = str_repeat('a', 40);
                break;
            case 'path': $pack['dist']['type'] = 'path';
                break;
            case 'both':
            case 'source':
                $packages['psr/log']['source'] = ['type' => 'path', 'url' => '../local'];
                if ($case === 'source') {
                    break;
                }
                // Fall through to combine both local inputs.
            case 'local': $packages['psr/log']['dist']['url'] = 'file:///tmp/local.zip';
                break;
            case 'shasum': $pack['dist']['shasum'] = str_repeat('f', 40);
                break;
            case 'zero': $pack['version'] = '0.0.0';
                break;
            case 'cycle': $pack['require']['axiomasoft/corex'] = '^2';
                break;
            case 'crm': $pack['name'] = 'products/flex-crm';
                break;
            case 'store':
                $store = array_column(readJson('/repo/profiles/store/composer.lock')['packages'], null, 'name');
                $packages[] = $store['axiomasoft/commerz'];
                $root['axiomasoft/commerz'] = $store['axiomasoft/commerz']['version'];
        }
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($reason);
        ReadWorkspace::validate('cms', $packages, $this->input->workspace->origins, $root);
    }

    public function test_incomplete_discovery_and_hidden_registration(): void
    {
        $plan = (new CompileProfile)->handle($this->input);
        $facts = $this->probe();
        $facts['discovery'] = [];
        $facts['configKeys'][] = 'Commerz-extra';
        $facts['registrations'][] = ['unexpected', $plan->providers()[0], true];
        $errors = (new InspectBoot)->handle($plan, new BootCapture($facts))->errors;
        self::assertContains('unexpected discovery', $errors);
        self::assertContains('unexpected configKeys', $errors);
        self::assertContains('registration trace drift', $errors);
    }

    public function test_single_writer(): void
    {
        $owners = (new CompileProfile)->handle($this->input)->writers;
        $this->expectExceptionMessage('two writers media');
        CompileProfile::claim($owners, 'media', 'studio/other');
    }

    public function test_template_and_tagged_activation(): void
    {
        $result = $this->probe([], 'module');
        self::assertSame([false, true, false], $result['gate']);
        self::assertFalse($result['before']);
        self::assertSame('inspectPickup', $result['button']);
        self::assertSame('studio/pickup:tenant', $result['read']['schema']);
    }
}
