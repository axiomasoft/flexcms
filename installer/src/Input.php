<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Bootstrap;

use DateTimeImmutable;
use FlexCMS\Delivery\Bootstrap\Data\DatabaseConnectionSpec;
use FlexCMS\Delivery\Bootstrap\Data\InputStream;
use FlexCMS\Delivery\Bootstrap\Data\InstallLocation;
use FlexCMS\Delivery\Bootstrap\Data\SetupInput;
use FlexCMS\Delivery\Trust\CanonicalJson;
use FlexCMS\Delivery\Trust\TrustException;

final readonly class Input
{
    private const array FORBIDDEN_CLI_FLAGS = [
        'activation-key',
        'activation_key',
        'key',
        'license-key',
        'password',
        'app-password',
        'app-db-password',
        'control-password',
        'control-db-password',
        'admin-password',
        'secret',
        'token',
        'app-key',
    ];

    /**
     * Normalizes CLI flags + interactive dialogue OR structured stdin/0600-file JSON into one SetupInput.
     *
     * @param  list<string>  $arguments
     */
    public function read(array $arguments, InputStream $input): SetupInput
    {
        $flags = $this->parseCliFlags($arguments);

        if (isset($flags['input-file'])) {
            $filePath = $flags['input-file'];
            $payload = $this->readProtectedFile($filePath);
        } elseif ($input->isInteractive()) {
            $payload = $this->readInteractive($flags, $input);
        } else {
            $raw = trim($input->readAll());
            if ($raw === '') {
                throw new BootstrapException(
                    'input',
                    'empty_stdin',
                    'Structured JSON input on stdin or --input-file is required in non-interactive mode.',
                    'provide_json_stdin_or_0600_input_file',
                );
            }
            try {
                $decoded = CanonicalJson::decodeStrict($raw);
            } catch (TrustException $e) {
                throw new BootstrapException(
                    'input',
                    $e->errorCode,
                    'Invalid JSON input: '.$e->getMessage(),
                    'fix_input_json',
                    [],
                    $e,
                );
            }
            if (! is_array($decoded) || array_is_list($decoded)) {
                throw new BootstrapException('input', 'invalid_input_root', 'Input JSON must be an object.', 'fix_input_json');
            }
            $payload = $decoded;
        }

        // CLI non-secret flags override defaults if absent in payload, or must agree if present
        foreach (['profile', 'domain', 'target-dir', 'desired-release', 'issuer-url', 'catalog-url'] as $cliKey) {
            if (! isset($flags[$cliKey])) {
                continue;
            }
            $mapped = match ($cliKey) {
                'target-dir' => 'targetDir',
                'desired-release' => 'desiredRelease',
                'issuer-url' => 'issuerBaseUrl',
                'catalog-url' => 'catalogBaseUrl',
                default => $cliKey,
            };
            if (isset($payload[$mapped]) && $payload[$mapped] !== $flags[$cliKey]) {
                throw new BootstrapException(
                    'input',
                    'cli_payload_mismatch',
                    "CLI argument --{$cliKey} conflicts with input field {$mapped}.",
                    'align_cli_and_input',
                    ['field' => $mapped],
                );
            }
            $payload[$mapped] = $flags[$cliKey];
        }

        return $this->normalize($payload);
    }

    /**
     * @param  list<string>  $arguments
     * @return array<string, string>
     */
    private function parseCliFlags(array $arguments): array
    {
        $flags = [];
        $count = count($arguments);
        for ($i = 0; $i < $count; $i++) {
            $arg = $arguments[$i];
            if (! str_starts_with($arg, '--')) {
                continue;
            }
            $body = substr($arg, 2);
            $eqPos = strpos($body, '=');
            if ($eqPos !== false) {
                $name = strtolower(substr($body, 0, $eqPos));
                $value = substr($body, $eqPos + 1);
            } else {
                $name = strtolower($body);
                if ($i + 1 < $count && ! str_starts_with($arguments[$i + 1], '--')) {
                    $value = $arguments[++$i];
                } else {
                    $value = '1';
                }
            }

            if (in_array($name, self::FORBIDDEN_CLI_FLAGS, true)
                || str_contains($name, 'password')
                || str_contains($name, 'secret')
                || str_contains($name, 'key')) {
                throw new BootstrapException(
                    'input',
                    'secret_in_cli_arguments',
                    "Secret parameter '--{$name}' is forbidden in command-line arguments; pass secrets via stdin or 0600 file.",
                    'remove_secrets_from_cli_args',
                    ['flag' => $name],
                );
            }

            if (preg_match('/password\s*=/i', $value) === 1 || preg_match('#://[^/\s]+:[^@\s]+@#', $value) === 1) {
                throw new BootstrapException(
                    'input',
                    'secret_in_cli_arguments',
                    "Credential value detected in CLI argument '--{$name}'.",
                    'remove_secrets_from_cli_args',
                    ['flag' => $name],
                );
            }

            $flags[$name] = $value;
        }

        return $flags;
    }

    /**
     * @return array<string, mixed>
     */
    private function readProtectedFile(string $path): array
    {
        if (! is_file($path) || is_link($path)) {
            throw new BootstrapException(
                'input',
                'input_file_unreadable',
                'Protected input file does not exist or is a symlink.',
                'provide_regular_0600_input_file',
            );
        }
        $perms = fileperms($path);
        if ($perms === false || (($perms & 0077) !== 0)) {
            throw new BootstrapException(
                'input',
                'insecure_input_file_permissions',
                'Protected input file must have mode 0600 (no group/other access).',
                'chmod_0600_input_file',
            );
        }
        $raw = file_get_contents($path);
        if ($raw === false || trim($raw) === '') {
            throw new BootstrapException('input', 'input_file_unreadable', 'Protected input file is empty.', 'fix_input_file');
        }
        try {
            $decoded = CanonicalJson::decodeStrict($raw);
        } catch (TrustException $e) {
            throw new BootstrapException('input', $e->errorCode, 'Invalid input file JSON: '.$e->getMessage(), 'fix_input_file', [], $e);
        }
        if (! is_array($decoded) || array_is_list($decoded)) {
            throw new BootstrapException('input', 'invalid_input_root', 'Input file JSON must be an object.', 'fix_input_file');
        }

        return $decoded;
    }

    /**
     * @param  array<string, string>  $flags
     * @return array<string, mixed>
     */
    private function readInteractive(array $flags, InputStream $input): array
    {
        $profile = $flags['profile'] ?? $input->prompt('Profile (cms|store)', 'cms');
        $domain = $flags['domain'] ?? $input->prompt('Primary domain');
        $targetDir = $flags['target-dir'] ?? $input->prompt('Installation root directory');
        $desiredRelease = $flags['desired-release'] ?? $input->prompt('Desired release', 'b1');
        $issuerBaseUrl = $flags['issuer-url'] ?? $input->prompt('Issuer URL');
        $catalogBaseUrl = $flags['catalog-url'] ?? $input->prompt('Catalog URL', $issuerBaseUrl);
        $testModeStr = $input->prompt('Confirm testMode (yes|no)', 'yes');
        $activationKey = $input->prompt('Activation key');
        $appHost = $input->prompt('App DB host', '127.0.0.1');
        $appPort = (int) $input->prompt('App DB port', '5432');
        $appDb = $input->prompt('App DB name');
        $appUser = $input->prompt('App DB user', 'postgres');
        $appPass = $input->prompt('App DB password');
        $appMarker = $input->prompt('App DB marker', 'app-01');
        $ctrlHost = $input->prompt('Control DB host', $appHost);
        $ctrlPort = (int) $input->prompt('Control DB port', (string) $appPort);
        $ctrlDb = $input->prompt('Control DB name');
        $ctrlUser = $input->prompt('Control DB user', $appUser);
        $ctrlPass = $input->prompt('Control DB password');
        $ctrlMarker = $input->prompt('Control DB marker', 'control-01');
        $adminEmail = $input->prompt('First administrator email', 'admin@'.$domain);
        $adminPassword = $input->prompt('First administrator password');
        $installationId = $input->prompt('Installation ID (blank for auto)', '');
        $activationId = $input->prompt('Activation ID (blank for auto)', '');
        $operationId = $input->prompt('Operation ID (blank for auto)', '');

        return [
            'profile' => $profile,
            'domain' => $domain,
            'targetDir' => $targetDir,
            'desiredRelease' => $desiredRelease,
            'issuerBaseUrl' => $issuerBaseUrl,
            'catalogBaseUrl' => $catalogBaseUrl,
            'testMode' => in_array(strtolower($testModeStr), ['1', 'true', 'yes', 'y'], true),
            'activationKey' => $activationKey,
            'appDb' => [
                'host' => $appHost,
                'port' => $appPort,
                'database' => $appDb,
                'username' => $appUser,
                'password' => $appPass,
                'marker' => $appMarker,
            ],
            'controlDb' => [
                'host' => $ctrlHost,
                'port' => $ctrlPort,
                'database' => $ctrlDb,
                'username' => $ctrlUser,
                'password' => $ctrlPass,
                'marker' => $ctrlMarker,
            ],
            'adminEmail' => $adminEmail,
            'adminPassword' => $adminPassword,
            'installationId' => $installationId,
            'activationId' => $activationId,
            'operationId' => $operationId,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function normalize(array $data): SetupInput
    {
        $profile = strtolower(trim((string) ($data['profile'] ?? '')));
        if (! in_array($profile, ['cms', 'store'], true)) {
            throw new BootstrapException(
                'input',
                'invalid_profile',
                "Unsupported profile '{$profile}'; expected 'cms' or 'store'.",
                'select_valid_profile',
                ['profile' => $profile],
            );
        }

        $product = isset($data['product']) && is_string($data['product']) && $data['product'] !== ''
            ? $data['product']
            : ($profile === 'store' ? 'flexstore' : 'flexcms');

        $domain = strtolower(trim((string) ($data['domain'] ?? '')));
        if ($domain === '' || preg_match('/^[a-z0-9][a-z0-9.-]{1,251}[a-z0-9]$/', $domain) !== 1 || str_contains($domain, '..')) {
            throw new BootstrapException(
                'input',
                'invalid_domain',
                'Primary domain must be a valid DNS hostname.',
                'provide_valid_domain',
            );
        }

        $targetDir = trim((string) ($data['targetDir'] ?? ''));
        if ($targetDir === '' || ! str_starts_with($targetDir, '/')) {
            throw new BootstrapException(
                'input',
                'invalid_target_dir',
                'targetDir must be an absolute filesystem path.',
                'provide_absolute_target_dir',
            );
        }

        $desiredRelease = trim((string) ($data['desiredRelease'] ?? ''));
        if ($desiredRelease === '') {
            throw new BootstrapException('input', 'missing_desired_release', 'desiredRelease is required.', 'provide_desired_release');
        }

        $activationKey = (string) ($data['activationKey'] ?? '');
        if ($activationKey === '') {
            throw new BootstrapException('input', 'missing_activation_key', 'activationKey is required.', 'provide_activation_key');
        }

        $issuerBaseUrl = rtrim(trim((string) ($data['issuerBaseUrl'] ?? '')), '/');
        if ($issuerBaseUrl === '' || preg_match('#^https?://#i', $issuerBaseUrl) !== 1) {
            throw new BootstrapException('input', 'invalid_issuer_url', 'issuerBaseUrl must be a valid http(s) URL.', 'provide_valid_issuer_url');
        }

        $catalogBaseUrl = rtrim(trim((string) ($data['catalogBaseUrl'] ?? $issuerBaseUrl)), '/');
        if ($catalogBaseUrl === '' || preg_match('#^https?://#i', $catalogBaseUrl) !== 1) {
            throw new BootstrapException('input', 'invalid_catalog_url', 'catalogBaseUrl must be a valid http(s) URL.', 'provide_valid_catalog_url');
        }

        $appDb = $this->parseDbSpec($data['appDb'] ?? null, 'appDb');
        $controlDb = $this->parseDbSpec($data['controlDb'] ?? null, 'controlDb');

        $adminEmail = trim((string) ($data['adminEmail'] ?? ''));
        if ($adminEmail === '' || filter_var($adminEmail, FILTER_VALIDATE_EMAIL) === false) {
            throw new BootstrapException('input', 'invalid_admin_email', 'A valid adminEmail is required.', 'provide_valid_admin_email');
        }
        $adminPassword = (string) ($data['adminPassword'] ?? '');
        if (strlen($adminPassword) < 8) {
            throw new BootstrapException('input', 'weak_admin_password', 'adminPassword must be at least 8 characters.', 'provide_strong_admin_password');
        }

        $installationId = trim((string) ($data['installationId'] ?? ''));
        if ($installationId === '') {
            $installationId = 'inst-'.bin2hex(random_bytes(8));
        }
        $activationId = trim((string) ($data['activationId'] ?? ''));
        if ($activationId === '') {
            $activationId = 'act-'.bin2hex(random_bytes(8));
        }
        $operationId = trim((string) ($data['operationId'] ?? ''));
        if ($operationId === '') {
            $operationId = self::generateUuidV4();
        }

        $location = new InstallLocation(
            rootDir: $targetDir,
            privateDir: isset($data['privateDir']) && is_string($data['privateDir']) ? $data['privateDir'] : null,
            releasesDir: isset($data['releasesDir']) && is_string($data['releasesDir']) ? $data['releasesDir'] : null,
            sharedDir: isset($data['sharedDir']) && is_string($data['sharedDir']) ? $data['sharedDir'] : null,
            stagingDir: isset($data['stagingDir']) && is_string($data['stagingDir']) ? $data['stagingDir'] : null,
            currentLink: isset($data['currentLink']) && is_string($data['currentLink']) ? $data['currentLink'] : null,
        );

        $now = null;
        if (isset($data['now']) && is_string($data['now']) && $data['now'] !== '') {
            $now = CanonicalJson::parseRfc3339Utc($data['now'], 'now');
        }

        $stage1Command = null;
        if (isset($data['stage1Command']) && is_array($data['stage1Command'])) {
            $stage1Command = array_values(array_map('strval', $data['stage1Command']));
        }

        return new SetupInput(
            installationId: $installationId,
            activationId: $activationId,
            operationId: $operationId,
            profile: $profile,
            product: $product,
            domain: $domain,
            desiredRelease: $desiredRelease,
            testMode: (bool) ($data['testMode'] ?? false),
            location: $location,
            appDb: $appDb,
            controlDb: $controlDb,
            activationKey: $activationKey,
            adminEmail: $adminEmail,
            adminPassword: $adminPassword,
            issuerBaseUrl: $issuerBaseUrl,
            catalogBaseUrl: $catalogBaseUrl,
            allowStudio: (bool) ($data['allowStudio'] ?? false),
            allowedStudioIssuers: array_values(array_map('strval', (array) ($data['allowedStudioIssuers'] ?? []))),
            minFreeBytes: isset($data['minFreeBytes']) ? (int) $data['minFreeBytes'] : 10_485_760,
            now: $now,
            stage1Command: $stage1Command,
            dropAfterCommit: (bool) ($data['dropAfterCommit'] ?? false),
            stage1CommitToken: isset($data['stage1CommitToken']) && is_string($data['stage1CommitToken']) ? $data['stage1CommitToken'] : null,
        );
    }

    private function parseDbSpec(mixed $raw, string $label): DatabaseConnectionSpec
    {
        if (! is_array($raw) || array_is_list($raw)) {
            throw new BootstrapException('input', 'missing_db_config', "Database configuration '{$label}' is required.", 'provide_two_db_configs', ['db' => $label]);
        }
        $host = trim((string) ($raw['host'] ?? ''));
        $port = (int) ($raw['port'] ?? 5432);
        $database = trim((string) ($raw['database'] ?? ''));
        $username = trim((string) ($raw['username'] ?? ''));
        $password = (string) ($raw['password'] ?? '');
        $marker = trim((string) ($raw['marker'] ?? ''));
        $sslMode = trim((string) ($raw['sslMode'] ?? 'prefer'));

        if ($host === '' || $port < 1 || $port > 65535 || $database === '' || $username === '' || $marker === '') {
            throw new BootstrapException('input', 'invalid_db_config', "Incomplete database configuration for '{$label}'.", 'provide_two_db_configs', ['db' => $label]);
        }

        return new DatabaseConnectionSpec($host, $port, $database, $username, $password, $marker, $sslMode);
    }

    private static function generateUuidV4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
