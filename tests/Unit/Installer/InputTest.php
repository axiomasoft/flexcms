<?php

declare(strict_types=1);

namespace Tests\Unit\Installer;

use FlexCMS\Delivery\Bootstrap\BootstrapException;
use FlexCMS\Delivery\Bootstrap\Data\InputStream;
use FlexCMS\Delivery\Bootstrap\Data\SetupInput;
use FlexCMS\Delivery\Bootstrap\Input;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Input::class)]
final class InputTest extends TestCase
{
    private string $tmpDir = '';

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir().'/flexcms_input_test_'.bin2hex(random_bytes(6));
        mkdir($this->tmpDir, 0700, true);
    }

    protected function tearDown(): void
    {
        $entries = @scandir($this->tmpDir);
        if (is_array($entries)) {
            foreach ($entries as $entry) {
                if ($entry !== '.' && $entry !== '..') {
                    @unlink($this->tmpDir.'/'.$entry);
                }
            }
        }
        @rmdir($this->tmpDir);
    }

    public function test_reads_and_normalizes_json_from_stdin(): void
    {
        $json = json_encode($this->validPayload(['domain' => 'SHOP.EXAMPLE.COM', 'profile' => 'STORE']), JSON_THROW_ON_ERROR);
        $setup = (new Input)->read([], InputStream::fromJsonStdin($json));

        self::assertSame('store', $setup->profile);
        self::assertSame('flexstore', $setup->product);
        self::assertSame('shop.example.com', $setup->domain);
        self::assertSame('/opt/flexcms', $setup->location->rootDir);
        self::assertSame('https://issuer.example', $setup->issuerBaseUrl);
        self::assertSame('https://issuer.example', $setup->catalogBaseUrl);
        self::assertSame('app_db', $setup->appDb->database);
        self::assertSame('ctrl_db', $setup->controlDb->database);
        self::assertNotNull($setup->now);
        self::assertSame('2026-12-26T12:00:00Z', $setup->now->format('Y-m-d\TH:i:s\Z'));
    }

    public function test_reads_protected0600_input_file_and_rejects_insecure_permissions_or_symlink(): void
    {
        $goodFile = $this->tmpDir.'/good.json';
        file_put_contents($goodFile, json_encode($this->validPayload(), JSON_THROW_ON_ERROR));
        chmod($goodFile, 0600);

        $setup = (new Input)->read(["--input-file={$goodFile}"], InputStream::fromJsonStdin(''));
        self::assertSame('cms', $setup->profile);

        $worldReadable = $this->tmpDir.'/open.json';
        file_put_contents($worldReadable, json_encode($this->validPayload(), JSON_THROW_ON_ERROR));
        chmod($worldReadable, 0644);
        $this->assertThrowsCode(
            'insecure_input_file_permissions',
            fn (): SetupInput => (new Input)->read(["--input-file={$worldReadable}"], InputStream::fromJsonStdin('')),
        );

        $link = $this->tmpDir.'/link.json';
        symlink($goodFile, $link);
        $this->assertThrowsCode(
            'input_file_unreadable',
            fn (): SetupInput => (new Input)->read(["--input-file={$link}"], InputStream::fromJsonStdin('')),
        );
    }

    public function test_rejects_secrets_in_cli_arguments_and_conflicting_flags(): void
    {
        $stdin = InputStream::fromJsonStdin(json_encode($this->validPayload(), JSON_THROW_ON_ERROR));

        foreach ([
            ['--password=secret'],
            ['--activation-key=act-123'],
            ['--db-secret=xyz'],
            ['--app-key=base64:abc'],
            ['--issuer-url=https://user:pass@issuer.example'],
            ['--domain=example.com?password=abc'],
        ] as $args) {
            $this->assertThrowsCode('secret_in_cli_arguments', static fn (): SetupInput => (new Input)->read($args, $stdin));
        }

        $this->assertThrowsCode(
            'cli_payload_mismatch',
            static fn (): SetupInput => (new Input)->read(['--domain=other.example'], $stdin),
        );
    }

    public function test_rejects_empty_or_malformed_stdin_and_invalid_fields(): void
    {
        $this->assertThrowsCode('empty_stdin', static fn (): SetupInput => (new Input)->read([], InputStream::fromJsonStdin('   ')));
        $this->assertThrowsCode('invalid_input_root', static fn (): SetupInput => (new Input)->read([], InputStream::fromJsonStdin('[]')));
        $this->assertThrowsCode('duplicate_json_key', static fn (): SetupInput => (new Input)->read([], InputStream::fromJsonStdin('{"a":1,"a":2}')));

        $cases = [
            ['invalid_profile', ['profile' => 'enterprise']],
            ['invalid_domain', ['domain' => 'bad..domain.com']],
            ['invalid_target_dir', ['targetDir' => 'relative/path']],
            ['missing_desired_release', ['desiredRelease' => '']],
            ['missing_activation_key', ['activationKey' => '']],
            ['invalid_issuer_url', ['issuerBaseUrl' => 'ftp://issuer.example']],
            ['invalid_admin_email', ['adminEmail' => 'not-an-email']],
            ['weak_admin_password', ['adminPassword' => 'short']],
            ['missing_db_config', ['appDb' => null]],
            ['invalid_db_config', ['controlDb' => ['host' => 'db', 'port' => 70000, 'database' => 'd', 'username' => 'u', 'marker' => 'm']]],
        ];

        foreach ($cases as [$expectedCode, $override]) {
            $json = json_encode($this->validPayload($override), JSON_THROW_ON_ERROR);
            $this->assertThrowsCode($expectedCode, static fn (): SetupInput => (new Input)->read([], InputStream::fromJsonStdin($json)));
        }
    }

    public function test_reads_interactive_dialogue(): void
    {
        $stream = InputStream::fromInteractiveLines([
            '', // default profile cms
            'site.example',
            '/srv/site',
            'b2',
            'https://issuer.example/',
            '', // default catalog url = issuer url
            'yes',
            'act-secret-key',
            '127.0.0.1',
            '5432',
            'app_db',
            'postgres',
            'app-pass',
            'app-marker',
            '', // default ctrl host
            '', // default ctrl port
            'ctrl_db',
            '', // default ctrl user
            'ctrl-pass',
            'ctrl-marker',
            'owner@site.example',
            'VeryStrongPass123!',
            'inst-1',
            'act-1',
            'op-1',
        ]);

        $setup = (new Input)->read([], $stream);

        self::assertSame('cms', $setup->profile);
        self::assertSame('site.example', $setup->domain);
        self::assertSame('/srv/site', $setup->location->rootDir);
        self::assertSame('b2', $setup->desiredRelease);
        self::assertTrue($setup->testMode);
        self::assertSame('inst-1', $setup->installationId);
        self::assertSame('act-1', $setup->activationId);
        self::assertSame('op-1', $setup->operationId);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function validPayload(array $overrides = []): array
    {
        return array_replace([
            'profile' => 'cms',
            'domain' => 'example.com',
            'targetDir' => '/opt/flexcms',
            'desiredRelease' => 'b1',
            'issuerBaseUrl' => 'https://issuer.example/',
            'activationKey' => 'act-key-123',
            'now' => '2026-12-26T12:00:00Z',
            'appDb' => [
                'host' => '127.0.0.1',
                'port' => 5432,
                'database' => 'app_db',
                'username' => 'app_user',
                'password' => 'app_pass',
                'marker' => 'app-01',
            ],
            'controlDb' => [
                'host' => '127.0.0.1',
                'port' => 5432,
                'database' => 'ctrl_db',
                'username' => 'ctrl_user',
                'password' => 'ctrl_pass',
                'marker' => 'ctrl-01',
            ],
            'adminEmail' => 'admin@example.com',
            'adminPassword' => 'StrongPassword123!',
        ], $overrides);
    }

    /** @param callable(): mixed $fn */
    private function assertThrowsCode(string $expectedCode, callable $fn): void
    {
        try {
            $fn();
            self::fail("Expected BootstrapException with errorCode '{$expectedCode}'.");
        } catch (BootstrapException $e) {
            self::assertSame($expectedCode, $e->errorCode);
        }
    }
}
