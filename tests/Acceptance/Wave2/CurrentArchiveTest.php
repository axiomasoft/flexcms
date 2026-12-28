<?php

declare(strict_types=1);

namespace FlexCMS\Tests\Acceptance\Wave2;

use FlexCMS\Delivery\Bootstrap\ArtifactVerifier;
use FlexCMS\Delivery\Bootstrap\BootstrapException;
use FlexCMS\Delivery\Bootstrap\Data\DownloadResult;
use FlexCMS\Delivery\Bootstrap\Data\InstallLocation;
use FlexCMS\Delivery\Bootstrap\Setup;
use FlexCMS\Delivery\Bootstrap\StagingTree;
use FlexCMS\Delivery\Schema\SchemaComposition;
use FlexCMS\Delivery\Trust\Data\ReleaseExpectation;
use FlexCMS\Delivery\Trust\Data\VerificationPurpose;
use FlexCMS\Delivery\Trust\EnvelopeVerifier;
use FlexCMS\Delivery\Trust\ReleaseVerifier;
use FlexCMS\Release\BuildSetup;
use FlexCMS\Release\LocalAutoload;
use FlexCMS\Release\SetupSources;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\Publisher\PublisherKeyring;
use ZipArchive;

if (! class_exists(Setup::class)) {
    require_once dirname(__DIR__, 3).'/tools/release/LocalAutoload.php';
    LocalAutoload::register(dirname(__DIR__, 3));
}
require_once dirname(__DIR__, 3).'/tools/release/BuildSetup.php';
require_once dirname(__DIR__, 2).'/Support/Publisher/PublisherKeyring.php';

final class CurrentArchiveTest extends TestCase
{
    private string $work;

    private const array PHP = [PHP_BINARY, '-d', 'memory_limit=512M', '-d', 'display_errors=stderr'];

    private const string MIGRATION = 'packages/content/database/migrations/tenant/2026_12_16_000100_create_cms_content_tables.php';

    protected function setUp(): void
    {
        $this->work = sys_get_temp_dir().'/archive-'.bin2hex(random_bytes(8));
        mkdir($this->work, 0700);
    }

    protected function tearDown(): void
    {
        (new StagingTree)->cleanupAttempt($this->work);
    }

    public function test_standalone_setup(): void
    {
        $keys = PublisherKeyring::deterministicTestFixture();
        $setup = (new BuildSetup)->build(SetupSources::discover(dirname(__DIR__, 3)),
            $keys->trustRoots(), $this->work.'/flex-setup.php');
        $process = new Process([...self::PHP, $setup->path, 'self-check'], $this->work);
        $result = json_decode($process->mustRun()->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        self::assertTrue($result['ok']);
        self::assertFalse($result['autoloadLoaded']);
        self::assertSame([$setup->path], $result['includedFiles']);
        self::assertSame($keys->trustRoots()->trustSetDigest, $result['trustSetDigest']);
    }

    public function test_signed_composition_rejection_and_offline_boot(): void
    {
        $profile = getenv('PROFILE');
        $store = $profile === 'store';
        $env = new EnvelopeVerifier(PublisherKeyring::deterministicTestFixture()->trustRoots());
        $payload = $env->verify(file_get_contents('/release/manifest.json'), VerificationPurpose::Release);
        $manifest = (new ReleaseVerifier($env))->verify($payload, new ReleaseExpectation(
            $store ? 'flexstore' : 'flexcms', $profile,
            ['php' => '8.5', 'laravel' => 13, 'postgresql' => 17, 'os' => 'linux', 'architecture' => php_uname('m')],
            new \DateTimeImmutable, desiredRelease: 'b1',
        ));
        self::assertSame(getenv('CANDIDATE_SHA'), $manifest->sourceCommit);
        self::assertSame($manifest->packageSetDigest, hash_file('sha256', '/release/plan.json'));
        self::assertSame($manifest->composerLockDigest, hash_file('sha256', 'composer.lock'));
        $saved = $this->work.'/application.zip';
        copy('/release/application.zip', $saved);
        $download = new DownloadResult($saved, $manifest->size, $manifest->artifactDigest, 'local');
        $archive = (new ArtifactVerifier)->verify($manifest, $download);
        $target = new InstallLocation($this->work);
        $staging = new StagingTree;
        $active = $staging->prepare($archive, $manifest, $target, 'first');
        symlink($active->treeDir, $target->currentLink);
        $root = $active->treeDir;
        $plan = json_decode(file_get_contents("$root/bootstrap/plan.json"), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(SchemaComposition::CURRENT, $plan['schemaModules']);
        $map = json_decode(file_get_contents("$root/profiles/schema-map.json"), true, flags: JSON_THROW_ON_ERROR);
        $modules = $map['profiles'][$profile]['schemaModules'];
        SchemaComposition::verifyFiles($modules, $root);
        self::assertSame(SchemaComposition::CURRENT, array_map(static fn ($module) => $module['version'], $modules));
        self::assertSame($store, is_dir("$root/packages/storefront"));
        self::assertSame($store, is_dir("$root/vendor/axiomasoft/commerz"));
        self::assertFileDoesNotExist("$root/vendor/bin/phpunit");
        self::assertFileDoesNotExist("$root/bootstrap/cache/config.php");
        foreach (array_keys($active->fileDigests) as $file) {
            if (str_starts_with($file, 'packages/') || str_starts_with($file, 'app/')
                || str_starts_with($file, 'installer/') || str_starts_with($file, 'themes/')) {
                self::assertSame(hash_file('sha256', dirname(__DIR__, 3).'/'.$file), $active->fileDigests[$file], $file);
            }
        }

        // Race between archive verification and extraction. Keep the uncompressed length identical.
        $changed = "$this->work/changed.zip";
        copy($saved, $changed);
        $badDownload = new DownloadResult($changed, $manifest->size, $manifest->artifactDigest, 'local');
        $prior = (new ArtifactVerifier)->verify($manifest, $badDownload);
        $zip = new ZipArchive;
        self::assertTrue($zip->open($changed));
        $marker = $this->work.'/executed';
        $code = str_pad("<?php touch('$marker');", filesize("$root/".self::MIGRATION));
        self::assertTrue($zip->addFromString(self::MIGRATION, $code));
        self::assertTrue($zip->close());
        try {
            (new ArtifactVerifier)->verify($manifest, $badDownload);
            self::fail('Changed archive accepted');
        } catch (BootstrapException $e) {
            self::assertContains($e->errorCode, ['archive_size_mismatch', 'archive_digest_mismatch']);
        }
        try {
            $staging->prepare($prior, $manifest, $target, 'changed');
            self::fail('Changed migration accepted');
        } catch (BootstrapException $e) {
            self::assertSame('release_composition_mismatch', $e->errorCode);
        }
        self::assertDirectoryDoesNotExist($target->stagingDir.'/changed');
        self::assertSame($root, readlink($target->currentLink));
        $replay = getenv('T27_REPLAY_DIR');
        if ($replay !== false) {
            self::assertSame(['.', '..'], scandir($replay));
        }
        $stage = $staging->prepare($archive, $manifest, $replay === false ? $target : new InstallLocation($replay),
            'offline', $active->fileDigests);
        self::assertSame($active->treeDigest, $stage->treeDigest);
        $dir = $stage->treeDir;
        $vars = ['PROFILE_PLAN_SHA256' => $manifest->packageSetDigest, 'APP_CONFIG_CACHE' => "$this->work/config.php",
            'APP_KEY' => 'base64:'.base64_encode(random_bytes(32)),
            'APP_PACKAGES_CACHE' => "$this->work/packages.php", 'APP_SERVICES_CACHE' => "$this->work/services.php",
            'LARAVEL_STORAGE_PATH' => "$this->work/storage"];
        mkdir("$this->work/storage/framework/views", 0700, true);
        copy(dirname(__DIR__, 3).'/tools/release/probe.php', "$this->work/probe.php");
        $probe = function () use ($dir, $vars): Process {
            $process = new Process([...self::PHP, "$this->work/probe.php"], $dir, $vars);
            $process->run();

            return $process;
        };
        foreach (['public/build/manifest.json' => null, self::MIGRATION => $code] as $path => $replacement) {
            $file = "$dir/$path";
            $good = file_get_contents($file);
            $replacement === null ? unlink($file) : file_put_contents($file, $replacement);
            $failed = $probe();
            self::assertFalse($failed->isSuccessful());
            self::assertStringContainsString("release digest $path", $failed->getErrorOutput().$failed->getOutput());
            self::assertFileDoesNotExist($marker);
            file_put_contents($file, $good);
        }
        foreach ([false, true] as $warm) {
            if ($warm) {
                (new Process([...self::PHP, 'artisan', 'config:cache'], $dir, $vars))->mustRun();
            }
            $boot = $probe();
            self::assertTrue($boot->isSuccessful(), $boot->getErrorOutput().$boot->getOutput());
            $facts = json_decode($boot->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame($warm, $facts['cached']);
            self::assertSame(array_keys($plan['modules']), $facts['modules']);
            self::assertSame($facts['modules'], $facts['discovery']);
            self::assertContains('admin/publication/prepare', $facts['routes']);
            self::assertContains('admin/content/editor/{nodeId}', $facts['routes']);
            self::assertContains('api/media/sources', $facts['routes']);
            self::assertContains('admin/extensions', $facts['routes']);
            self::assertSame($store, in_array('flexcms/storefront:tenant', $facts['schema'], true));

            // Listing route URIs does not exercise the name lookup used by Livewire's _startUpload.
            $upload = new Process([...self::PHP, '-r', <<<'PHP'
                require 'vendor/autoload.php';
                $app = require 'bootstrap/app.php';
                $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
                $url = Livewire\Facades\GenerateSignedUploadUrlFacade::forLocal();
                $request = Illuminate\Http\Request::create($url, 'POST');
                echo $app['router']->getRoutes()->match($request)->getName();
                PHP], $dir, $vars);
            self::assertSame('livewire.upload-file', $upload->mustRun()->getOutput());
        }
        $staging->verifyExistingTree($stage->attemptDir, $dir, $manifest, $active->fileDigests, true, $active->treeDigest);
        self::assertSame($root, readlink($target->currentLink));
    }
}
