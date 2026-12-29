<?php

declare(strict_types=1);

namespace FlexCMS\Bootstrapper;

use FlexCMS\Bootstrapper\Data\DatabaseConnectionSpec;
use FlexCMS\Bootstrapper\Data\EnvironmentReport;
use FlexCMS\Bootstrapper\Data\SetupInput;
use FlexCMS\Trust\Clients\Data\LocalState;
use FlexCMS\Trust\Clients\PrivateState;
use FlexCMS\Trust\Verify\Data\VerifiedManifest;
use PDO;
use PDOException;

final class Preflight
{
    public const int DISK_RESERVE_BYTES = 33_554_432; // 32 MiB reserve

    /**
     * Verified baseline T01 release sizes per profile (archive + unpacked tree).
     *
     * @var array<string, array{archive: int, expanded: int}>
     */
    public const array PROFILE_DISK_ESTIMATES = [
        'cms' => ['archive' => 21_555_734, 'expanded' => 69_143_154],
        'store' => ['archive' => 22_989_237, 'expanded' => 75_907_586],
    ];

    public const array BASE_EXTENSIONS = [
        'json',
        'hash',
        'openssl',
        'curl',
        'sodium',
        'zip',
        'pdo_pgsql',
    ];

    public const array PROFILE_EXTENSIONS = [
        'intl',
        'mbstring',
        'fileinfo',
        'gd',
        'dom',
        'xml',
        'ctype',
        'filter',
        'tokenizer',
    ];

    /** @var callable(string): (float|false) */
    private $diskFreeSpaceProvider;

    /** @var callable(): string */
    private $phpVersionProvider;

    /** @var callable(): string */
    private $sapiProvider;

    /** @var callable(string): bool */
    private $extensionLoadedProvider;

    /** @var callable(): list<string> */
    private $includedFilesProvider;

    /** @var callable(DatabaseConnectionSpec): array{connected: bool, serverVersionNum: int, identity: string, userTables: list<string>, clusterId?: string, error?: string} */
    private $databaseProbe;

    /**
     * @param  (callable(string): (float|false))|null  $diskFreeSpaceProvider
     * @param  (callable(): string)|null  $phpVersionProvider
     * @param  (callable(): string)|null  $sapiProvider
     * @param  (callable(string): bool)|null  $extensionLoadedProvider
     * @param  (callable(): list<string>)|null  $includedFilesProvider
     * @param  (callable(DatabaseConnectionSpec): array{connected: bool, serverVersionNum: int, identity: string, userTables: list<string>, clusterId?: string, error?: string})|null  $databaseProbe
     */
    public function __construct(
        private readonly bool $enforceNoAutoload = true,
        ?callable $diskFreeSpaceProvider = null,
        ?callable $phpVersionProvider = null,
        ?callable $sapiProvider = null,
        ?callable $extensionLoadedProvider = null,
        ?callable $includedFilesProvider = null,
        ?callable $databaseProbe = null,
    ) {
        $this->diskFreeSpaceProvider = $diskFreeSpaceProvider ?? static fn (string $path): float|false => @disk_free_space($path);
        $this->phpVersionProvider = $phpVersionProvider ?? static fn (): string => PHP_VERSION;
        $this->sapiProvider = $sapiProvider ?? static fn (): string => PHP_SAPI;
        $this->extensionLoadedProvider = $extensionLoadedProvider ?? static fn (string $ext): bool => extension_loaded($ext);
        $this->includedFilesProvider = $includedFilesProvider ?? static fn (): array => get_included_files();
        $this->databaseProbe = $databaseProbe ?? $this->defaultDatabaseProbe(...);
    }

    public static function requiredBytesForProfile(string $profile): int
    {
        $est = self::PROFILE_DISK_ESTIMATES[$profile] ?? self::PROFILE_DISK_ESTIMATES['store'];

        return $est['archive'] + (2 * $est['expanded']) + self::DISK_RESERVE_BYTES;
    }

    public static function requiredBytesForManifest(VerifiedManifest $manifest): int
    {
        return $manifest->size + (2 * $manifest->expandedSize) + self::DISK_RESERVE_BYTES;
    }

    public function availableDiskBytes(string $path): int
    {
        $probeDir = $this->findExistingAncestor($path);
        if ($probeDir === null) {
            return 0;
        }
        $raw = ($this->diskFreeSpaceProvider)($probeDir);

        return $raw === false ? 0 : (int) $raw;
    }

    public function inspect(SetupInput $input): EnvironmentReport
    {
        $errors = [];
        $firstErrorCode = null;
        $addError = static function (string $code, string $message) use (&$errors, &$firstErrorCode): void {
            if ($firstErrorCode === null) {
                $firstErrorCode = $code;
            }
            $errors[] = "{$code}: {$message}";
        };

        // 1. Verify NO vendor/autoload.php has been loaded before handoff
        $includedFiles = ($this->includedFilesProvider)();
        $autoloadLoaded = false;
        foreach ($includedFiles as $file) {
            $normalized = str_replace('\\', '/', $file);
            if (str_contains($normalized, '/vendor/autoload.php') || str_ends_with($normalized, 'vendor/autoload.php')) {
                $autoloadLoaded = true;
                break;
            }
        }
        if ($this->enforceNoAutoload && $autoloadLoaded) {
            $addError('autoload_violation', 'Stage 0 must not load vendor/autoload.php before Stage 1 handoff.');
        }

        // 2. CLI SAPI, PHP 8.5, 64-bit
        $sapi = ($this->sapiProvider)();
        if ($sapi !== 'cli') {
            $addError('unsupported_sapi', "Expected CLI SAPI, got '{$sapi}'.");
        }

        $phpVersion = ($this->phpVersionProvider)();
        if (preg_match('/^8\.5\./', $phpVersion) !== 1) {
            $addError('unsupported_php_version', "Expected PHP 8.5.x, got '{$phpVersion}'.");
        }

        $is64Bit = PHP_INT_SIZE >= 8;
        if (! $is64Bit) {
            $addError('unsupported_architecture', '64-bit PHP runtime is required.');
        }

        // 3. Extensions required for Stage 0 and target profile
        $requiredExtensions = array_values(array_unique(array_merge(self::BASE_EXTENSIONS, self::PROFILE_EXTENSIONS)));
        $missingExtensions = [];
        foreach ($requiredExtensions as $ext) {
            if (! ($this->extensionLoadedProvider)($ext)) {
                $missingExtensions[] = $ext;
            }
        }
        if ($missingExtensions !== []) {
            $addError('missing_extensions', 'Missing required PHP extensions: '.implode(', ', $missingExtensions));
        }

        // 4. Path consistency & filesystem checks (no private/shared inside current/public)
        $loc = $input->location;
        $paths = [$loc->rootDir, $loc->privateDir, $loc->releasesDir, $loc->sharedDir, $loc->stagingDir];
        foreach ([$loc->privateDir, $loc->sharedDir, $loc->stagingDir] as $protectedPath) {
            if (str_starts_with($protectedPath.'/', $loc->currentLink.'/')) {
                $addError('contradictory_paths', 'Protected state/shared directory must not reside inside current/.');
                break;
            }
        }

        // Ensure base directory exists or is creatable without creating foreign files
        $probeDir = $this->findExistingAncestor($loc->rootDir);
        if ($probeDir === null || ! is_writable($probeDir)) {
            $addError('target_not_writable', 'Installation target directory or its parent is not writable.');
        }

        // Check empty directory or valid resume state
        if (is_dir($loc->rootDir)) {
            $scan = scandir($loc->rootDir);
            $entries = array_values(array_diff($scan !== false ? $scan : [], ['.', '..']));
            $allowedExisting = ['private', 'releases', 'shared', 'flex-setup.php', 'current'];
            $foreign = array_values(array_diff($entries, $allowedExisting));
            if ($foreign !== []) {
                $addError('non_empty_foreign_target', 'Target directory contains unexpected files: '.implode(', ', array_slice($foreign, 0, 5)));
            }
            if (file_exists($loc->currentLink) && ! is_file($loc->statePath())) {
                $addError('foreign_active_installation', 'Target current link exists without matching private state.');
            }
        }

        // Check staging directory readiness BEFORE any network / delivery grant (UID-independent mode check)
        if (file_exists($loc->stagingDir) || is_link($loc->stagingDir)) {
            if (is_link($loc->stagingDir) || ! is_dir($loc->stagingDir)) {
                $addError('staging_not_writable', 'Staging path exists but is not a regular directory.');
            } else {
                $stPerms = @fileperms($loc->stagingDir);
                $ownerWritable = $stPerms !== false && (($stPerms & 0200) !== 0);
                if (! $ownerWritable || ! is_writable($loc->stagingDir)) {
                    $addError('staging_not_writable', 'Staging directory is not writable.');
                }
            }
        }

        // Check same filesystem across root, releases, staging, shared (for atomic rename)
        $sameFilesystem = true;
        $devs = [];
        foreach ($paths as $path) {
            $ancestor = $this->findExistingAncestor($path);
            if ($ancestor !== null) {
                $st = @stat($ancestor);
                if (is_array($st)) {
                    $devs[$st['dev']] = true;
                }
            }
        }
        if (count($devs) > 1) {
            $sameFilesystem = false;
            $addError('cross_filesystem_paths', 'Installation root, releases, staging, and shared paths must reside on the same filesystem.');
        }

        // 5. Free disk space check (archive + two unpacked trees + staging reserve based on T01 profile budget)
        $freeDiskRaw = $probeDir !== null ? ($this->diskFreeSpaceProvider)($probeDir) : false;
        $freeDiskBytes = $freeDiskRaw === false ? 0 : (int) $freeDiskRaw;
        $profileBudget = self::requiredBytesForProfile($input->profile);
        $requiredDiskBytes = $input->minFreeBytes !== null
            ? max($profileBudget, $input->minFreeBytes)
            : $profileBudget;
        if ($freeDiskBytes < $requiredDiskBytes) {
            $addError(
                'insufficient_disk_space',
                "Insufficient free disk space: {$freeDiskBytes} bytes available, {$requiredDiskBytes} bytes required for profile '{$input->profile}'.",
            );
        }

        // 6. Two independent PostgreSQL 17+ connections (app & control) with separate restore history
        $appProbe = ($this->databaseProbe)($input->appDb);
        $controlProbe = ($this->databaseProbe)($input->controlDb);
        $appConnected = $appProbe['connected'];
        $controlConnected = $controlProbe['connected'];
        $databasesSeparate = false;
        $appDbIdentity = $appConnected ? $appProbe['identity'] : null;
        $controlDbIdentity = $controlConnected ? $controlProbe['identity'] : null;
        $appClusterId = $appConnected && isset($appProbe['clusterId']) && $appProbe['clusterId'] !== ''
            ? $appProbe['clusterId']
            : null;
        $controlClusterId = $controlConnected && isset($controlProbe['clusterId']) && $controlProbe['clusterId'] !== ''
            ? $controlProbe['clusterId']
            : null;

        if (! $appConnected) {
            $addError('app_db_connection_failed', $appProbe['error'] ?? 'Unable to connect to app PostgreSQL database.');
        } elseif ($appProbe['serverVersionNum'] < 170000) {
            $addError('unsupported_pg_version', 'App database must be PostgreSQL 17 or newer.');
        }

        if (! $controlConnected) {
            $addError('control_db_connection_failed', $controlProbe['error'] ?? 'Unable to connect to control PostgreSQL database.');
        } elseif ($controlProbe['serverVersionNum'] < 170000) {
            $addError('unsupported_pg_version', 'Control database must be PostgreSQL 17 or newer.');
        }

        if ($appConnected && $controlConnected) {
            $sameIdentity = $appDbIdentity === $controlDbIdentity;
            $sameMarker = $input->appDb->marker === $input->controlDb->marker;
            $sameCluster = $appClusterId !== null && $controlClusterId !== null && $appClusterId === $controlClusterId;

            if ($sameIdentity || $sameMarker) {
                $addError('db_not_separate', 'App and control databases must be distinct PostgreSQL databases with distinct markers.');
            } elseif ($sameCluster) {
                $addError('db_same_cluster', 'App and control databases share the same PostgreSQL cluster; independent PITR restore history is required.');
            } else {
                $databasesSeparate = true;
            }

            // On fresh install (no private state yet), app DB must be empty.
            // On resume (state.json exists), verify real DB identities match persisted state before allowing non-empty DB!
            $existingTables = $appProbe['userTables'];
            if (is_file($loc->statePath())) {
                try {
                    $existingState = (new PrivateState)->load($loc);
                    if ($existingState instanceof LocalState) {
                        if (($existingState->appDbIdentity !== null && $existingState->appDbIdentity !== $appDbIdentity)
                            || ($existingState->controlDbIdentity !== null && $existingState->controlDbIdentity !== $controlDbIdentity)) {
                            $addError('environment_db_mismatch', 'Connected app or control database does not match persisted installation state.');
                        }
                    }
                } catch (\Throwable) {
                    // Corrupt state will be reported deterministically under lock
                }
            } elseif ($existingTables !== []) {
                $addError('app_db_not_empty', 'App database already contains tables without a resumable local state.');
            }
        }

        return new EnvironmentReport(
            passed: $errors === [],
            phpVersion: $phpVersion,
            sapi: $sapi,
            is64Bit: $is64Bit,
            checkedExtensions: $requiredExtensions,
            missingExtensions: $missingExtensions,
            freeDiskBytes: $freeDiskBytes,
            requiredDiskBytes: $requiredDiskBytes,
            sameFilesystem: $sameFilesystem,
            appDbConnected: $appConnected,
            controlDbConnected: $controlConnected,
            databasesSeparate: $databasesSeparate,
            autoloadLoaded: $autoloadLoaded,
            includedFiles: $includedFiles,
            errors: $errors,
            firstErrorCode: $firstErrorCode,
            appDbIdentity: $appDbIdentity,
            controlDbIdentity: $controlDbIdentity,
            appClusterId: $appClusterId,
            controlClusterId: $controlClusterId,
        );
    }

    /**
     * @return array{connected: bool, serverVersionNum: int, identity: string, userTables: list<string>, clusterId?: string, error?: string}
     */
    private function defaultDatabaseProbe(DatabaseConnectionSpec $spec): array
    {
        if (! extension_loaded('pdo_pgsql')) {
            return ['connected' => false, 'serverVersionNum' => 0, 'identity' => '', 'userTables' => [], 'error' => 'pdo_pgsql extension not loaded'];
        }
        try {
            $pdo = new PDO($spec->dsn(), $spec->username, $spec->password, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_TIMEOUT => 5,
            ]);
            $verStmt = $pdo->query('SHOW server_version_num');
            $dbStmt = $pdo->query('SELECT current_database()');
            $oidStmt = $pdo->query('SELECT oid FROM pg_database WHERE datname = current_database()');
            $addrStmt = $pdo->query("SELECT COALESCE(inet_server_addr()::text, 'local')");
            $portStmt = $pdo->query("SELECT COALESCE(inet_server_port()::text, '5432')");
            $verNum = $verStmt !== false ? (int) $verStmt->fetchColumn() : 0;
            $dbName = $dbStmt !== false ? (string) $dbStmt->fetchColumn() : '';
            $oid = $oidStmt !== false ? (string) $oidStmt->fetchColumn() : '';
            $addrRaw = $addrStmt !== false ? $addrStmt->fetchColumn() : false;
            $addr = is_string($addrRaw) && $addrRaw !== '' ? $addrRaw : 'local';
            $portRaw = $portStmt !== false ? $portStmt->fetchColumn() : false;
            $port = (is_string($portRaw) || is_int($portRaw)) && (string) $portRaw !== '' ? (string) $portRaw : '5432';
            $clusterId = "{$addr}:{$port}";
            try {
                $sysStmt = $pdo->query('SELECT system_identifier::text FROM pg_control_system()');
                $sysId = $sysStmt !== false ? $sysStmt->fetchColumn() : false;
                if (is_string($sysId) && $sysId !== '') {
                    $clusterId = $sysId;
                }
            } catch (PDOException) {
                // Fallback to server addr:port if pg_control_system() is restricted
            }
            $tablesStmt = $pdo->query("SELECT tablename FROM pg_tables WHERE schemaname = 'public' ORDER BY tablename");
            $rawTables = $tablesStmt !== false ? $tablesStmt->fetchAll(PDO::FETCH_COLUMN) : [];
            $tables = [];
            foreach ($rawTables as $table) {
                if (is_scalar($table)) {
                    $tables[] = (string) $table;
                }
            }

            return [
                'connected' => true,
                'serverVersionNum' => $verNum,
                'clusterId' => $clusterId,
                'identity' => "{$clusterId}/{$dbName}#{$oid}",
                'userTables' => $tables,
            ];
        } catch (PDOException) {
            // Never expose raw PDOException message (might echo DSN/credentials)
            return [
                'connected' => false,
                'serverVersionNum' => 0,
                'identity' => '',
                'userTables' => [],
                'error' => "PostgreSQL connection failed for marker '{$spec->marker}'.",
            ];
        }
    }

    private function findExistingAncestor(string $path): ?string
    {
        $current = $path;
        while ($current !== '' && ! file_exists($current)) {
            $parent = dirname($current);
            if ($parent === $current) {
                return null;
            }
            $current = $parent;
        }

        return file_exists($current) ? $current : null;
    }
}
