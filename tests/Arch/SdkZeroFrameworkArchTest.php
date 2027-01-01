<?php

declare(strict_types=1);

namespace Tests\Arch;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Ring-1 purity law for `core/sdk`: zero framework/kernel dependencies, zero I/O,
 * strict types, and minimal Composer manifest (`php` + `ext-json` only).
 */
final class SdkZeroFrameworkArchTest extends TestCase
{
    /** @var list<string> */
    private const array EXPECTED_SDK_FILES = [
        'Access/FieldAccessMode.php',
        'Access/PermissionCatalogContributor.php',
        'Access/PermissionDefinition.php',
        'Access/RolePresetGrant.php',
        'Attributes/AllowInTransaction.php',
        'Attributes/ExposeMcp.php',
        'Attributes/ExposeRest.php',
        'Attributes/ExposeWire.php',
        'Attributes/FromQuery.php',
        'Attributes/FromRoute.php',
        'Attributes/HitlPolicy.php',
        'Attributes/HttpMethod.php',
        'Attributes/IdempotencyPolicy.php',
        'Attributes/Operation.php',
        'Attributes/RequiresEntitlement.php',
        'Attributes/RequiresPermission.php',
        'Entity/EntityAccessDecision.php',
        'Entity/EntityAccessRequestItem.php',
        'Entity/EntityRef.php',
        'Entity/EntitySummaryItem.php',
        'Entity/EntityTypeContributor.php',
        'Entity/EntityTypeDescriptor.php',
        'Entity/EntityTypeKey.php',
        'Entity/RetentionProfile.php',
        'Events/ConsumerRegistration.php',
        'Hierarchy/LtreePathCodec.php',
        'ModuleContract.php',
        'Operations/JsonSchemaValueObject.php',
        'Operations/OperationContext.php',
        'Placements/AppPlacementDescriptor.php',
        'Placements/PlacementSlot.php',
        'Placements/PlacementSurfaceMode.php',
        'Placements/WithPlacements.php',
        'Settings/CmsSettingsHierarchy.php',
        'Settings/SettingsDtoContract.php',
        'Settings/SettingsScopeHierarchy.php',
        'ValueObjects/DateRangeValue.php',
        'ValueObjects/UuidV7.php',
    ];

    /** @var list<string> */
    private const array FORBIDDEN_NAMESPACE_PREFIXES = [
        'illuminate\\',
        'laravel\\',
        'symfony\\',
        'pdo\\',
        'predis\\',
        'guzzlehttp\\',
        'psr\\',
        'flex\\kernel\\',
        'flexchassis\\',
        'flexcrm\\',
    ];

    /** @var list<string> */
    private const array FORBIDDEN_CLASSES = [
        'pdo',
        'pdostatement',
        'pdoexception',
        'redis',
        'rediscluster',
        'redisexception',
        'curlhandle',
        'curlmultihandle',
        'mysqli',
        'memcached',
        'splfileobject',
        'splfileinfo',
        'spltempfileobject',
        'directoryiterator',
        'filesystemiterator',
        'recursivedirectoryiterator',
        'globiterator',
        'soapclient',
    ];

    /** @var list<string> */
    private const array FORBIDDEN_FUNCTIONS = [
        'file_get_contents', 'file_put_contents', 'fopen', 'fwrite', 'fputs', 'fread', 'fgets',
        'fclose', 'fflush', 'ftruncate', 'flock', 'file', 'readfile', 'tmpfile', 'tempnam',
        'unlink', 'mkdir', 'rmdir', 'rename', 'copy', 'touch', 'chmod', 'chown', 'symlink', 'link',
        'glob', 'scandir', 'opendir', 'readdir', 'is_file', 'is_dir', 'file_exists', 'is_readable',
        'is_writable', 'filesize', 'filemtime', 'realpath', 'parse_ini_file', 'move_uploaded_file',
        'exec', 'shell_exec', 'system', 'passthru', 'proc_open', 'popen', 'pcntl_exec', 'mail',
        'fsockopen', 'pfsockopen', 'gethostbyname', 'dns_get_record', 'header', 'setcookie',
        'session_start', 'error_log', 'syslog', 'getenv', 'putenv', 'env', 'ini_set', 'set_time_limit',
        'time', 'hrtime', 'microtime', 'date', 'gmdate', 'mktime', 'strtotime', 'sleep', 'usleep',
        'random_bytes', 'random_int', 'mt_rand', 'rand', 'uniqid', 'spl_autoload_register',
        'var_dump', 'print_r', 'printf', 'error_reporting',
    ];

    /** @var list<string> */
    private const array FORBIDDEN_FUNCTION_PREFIXES = [
        'curl_', 'socket_', 'stream_', 'mysqli_', 'pg_', 'ftp_', 'apcu_', 'posix_', 'pcntl_', 'shm_', 'sem_', 'msg_',
    ];

    /** @var list<string> */
    private const array FORBIDDEN_VARIABLES = [
        '$_ENV', '$_SERVER', '$_GET', '$_POST', '$_COOKIE', '$_FILES', '$_REQUEST', '$_SESSION', '$GLOBALS',
    ];

    /** @var list<string> */
    private const array AMBIGUOUS_CALLBACK_ONLY_FUNCTIONS = [
        'file', 'date', 'time', 'mail', 'copy', 'link', 'header', 'system', 'exec', 'sleep', 'rand',
    ];

    /** @var list<string> */
    private const array CALLBACK_ACCEPTING_FUNCTIONS = [
        'array_map', 'array_filter', 'array_reduce', 'array_walk', 'array_walk_recursive',
        'array_udiff', 'array_uintersect', 'usort', 'uasort', 'uksort',
        'call_user_func', 'call_user_func_array', 'forward_static_call', 'forward_static_call_array',
        'fromcallable', 'preg_replace_callback', 'register_shutdown_function', 'register_tick_function',
        'set_error_handler', 'set_exception_handler', 'spl_autoload_register', 'ob_start', 'iterator_apply',
    ];

    public function test_core_sdk_contains_expected_ring1_contracts_and_zero_framework_or_io_references(): void
    {
        $root = dirname(__DIR__, 2);
        $srcDir = $root.'/core/sdk/src';
        self::assertDirectoryExists($srcDir);

        $files = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($srcDir, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if (! $file instanceof \SplFileInfo || ! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $rel = str_replace('\\', '/', substr($file->getPathname(), strlen($srcDir) + 1));
            $code = (string) file_get_contents($file->getPathname());
            $files[$rel] = $code;
        }
        ksort($files);

        self::assertSame(
            self::EXPECTED_SDK_FILES,
            array_keys($files),
            'core/sdk/src must contain only consumed Ring-1 contracts.',
        );

        $violations = [];
        foreach ($files as $rel => $code) {
            self::assertMatchesRegularExpression(
                '/^<\?php\s+declare\(strict_types=1\);/',
                $code,
                "core/sdk/src/{$rel} must start with declare(strict_types=1).",
            );
            foreach (self::findViolations($code) as $v) {
                $violations[] = "core/sdk/src/{$rel}: {$v}";
            }
        }

        self::assertSame([], $violations, 'core/sdk/src must remain Ring-1 framework-free and zero-I/O.');
    }

    public function test_core_sdk_composer_manifest_declares_minimal_foundation_dependencies(): void
    {
        $path = dirname(__DIR__, 2).'/core/sdk/composer.json';
        self::assertFileExists($path);

        $manifest = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($manifest);
        self::assertSame('flexcms/sdk', $manifest['name'] ?? null);
        self::assertSame('MIT', $manifest['license'] ?? null);
        self::assertSame('foundation', $manifest['extra']['flexcms']['layer'] ?? null);

        $require = $manifest['require'] ?? null;
        self::assertIsArray($require);
        $keys = array_keys($require);
        sort($keys);
        self::assertSame(['ext-json', 'php'], $keys);
        self::assertSame('>=8.5 <8.7', $require['php']);
        self::assertSame('*', $require['ext-json']);
    }

    /** @return iterable<string, array{0: string}> */
    public static function forbiddenSnippets(): iterable
    {
        yield 'illuminate import' => ["<?php\ndeclare(strict_types=1);\nuse Illuminate\\Support\\Facades\\DB;\n"];
        yield 'kernel import' => ["<?php\ndeclare(strict_types=1);\nuse Flex\\Kernel\\Identifiers\\UuidV7;\n"];
        yield 'flexchassis import' => ["<?php\ndeclare(strict_types=1);\nuse FlexChassis\\Kernel\\Json\\JcsCanonicalizer;\n"];
        yield 'flexcrm import' => ["<?php\ndeclare(strict_types=1);\nuse FlexCrm\\Sdk\\ModuleManifest;\n"];
        yield 'file_get_contents' => ["<?php\ndeclare(strict_types=1);\n\$x = file_get_contents('/etc/hosts');\n"];
        yield 'getenv' => ["<?php\ndeclare(strict_types=1);\n\$x = getenv('APP_KEY');\n"];
        yield 'new PDO' => ["<?php\ndeclare(strict_types=1);\n\$x = new \\PDO('sqlite::memory:');\n"];
        yield 'require' => ["<?php\ndeclare(strict_types=1);\nrequire __DIR__.'/x.php';\n"];
        yield 'echo' => ["<?php\ndeclare(strict_types=1);\necho 'hi';\n"];
        yield 'superglobal' => ["<?php\ndeclare(strict_types=1);\n\$x = \$_ENV['A'];\n"];
        yield 'dynamic illuminate string' => ["<?php\ndeclare(strict_types=1);\n\$c = 'Illuminate\\\\Support\\\\Facades\\\\Cache';\n"];
    }

    #[DataProvider('forbiddenSnippets')]
    public function test_purity_scanner_rejects_forbidden_code(string $source): void
    {
        self::assertNotSame([], self::findViolations($source));
    }

    /** @return list<string> */
    private static function findViolations(string $phpCode): array
    {
        $tokens = array_values(array_filter(
            token_get_all($phpCode),
            static fn (array|string $token): bool => ! is_array($token)
                || ! in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_OPEN_TAG], true),
        ));

        $violations = [];
        $count = count($tokens);

        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];

            if (! is_array($token)) {
                if ($token === '`') {
                    $violations[] = 'backtick shell execution';
                }

                continue;
            }

            [$id, $text] = $token;

            if (in_array($id, [T_INCLUDE, T_INCLUDE_ONCE, T_REQUIRE, T_REQUIRE_ONCE, T_EVAL, T_ECHO, T_PRINT, T_INLINE_HTML], true)) {
                $violations[] = strtolower($text);

                continue;
            }

            if ($id === T_VARIABLE) {
                if (in_array($text, self::FORBIDDEN_VARIABLES, true)) {
                    $violations[] = $text;
                }

                continue;
            }

            if ($id === T_CONSTANT_ENCAPSED_STRING || $id === T_ENCAPSED_AND_WHITESPACE) {
                $literal = ltrim(strtolower(str_replace('\\\\', '\\', trim($text, '\'"'))), '\\');
                foreach (self::FORBIDDEN_NAMESPACE_PREFIXES as $prefix) {
                    if (str_starts_with($literal, $prefix)) {
                        $violations[] = 'string reference to '.$prefix;
                    }
                }
                if ($id === T_CONSTANT_ENCAPSED_STRING && self::isForbiddenFunction($literal)) {
                    if (! in_array($literal, self::AMBIGUOUS_CALLBACK_ONLY_FUNCTIONS, true)
                        || self::isCallbackInvocationContext($tokens, $i)) {
                        $violations[] = 'string callback/reference to '.$literal;
                    }
                }

                continue;
            }

            if (! in_array($id, [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE], true)) {
                continue;
            }

            $name = strtolower(ltrim($text, '\\'));
            if ($id === T_NAME_RELATIVE) {
                $name = substr($name, strlen('namespace\\'));
            }
            if ($id === T_STRING && self::isMemberOrDeclarationName($tokens, $i)) {
                continue;
            }

            foreach (self::FORBIDDEN_NAMESPACE_PREFIXES as $prefix) {
                if (str_starts_with($name.'\\', $prefix) || str_starts_with($name, $prefix)) {
                    $violations[] = $text;

                    continue 2;
                }
            }

            if (in_array($name, self::FORBIDDEN_CLASSES, true)) {
                $violations[] = $text;

                continue;
            }

            if (str_contains($name, '\\')) {
                continue;
            }

            if (self::isForbiddenFunction($name)) {
                $violations[] = $text;
            }
        }

        return $violations;
    }

    /** @param list<array{0: int, 1: string, 2: int}|string> $tokens */
    private static function isMemberOrDeclarationName(array $tokens, int $index): bool
    {
        $previous = $tokens[$index - 1] ?? null;
        $next = $tokens[$index + 1] ?? null;
        $previousId = is_array($previous) ? $previous[0] : $previous;

        if ($next === ':') {
            return true;
        }

        if ($previousId === T_FUNCTION || $previousId === T_CONST) {
            $beforePrevious = $tokens[$index - 2] ?? null;

            return ! is_array($beforePrevious) || $beforePrevious[0] !== T_USE;
        }

        return in_array($previousId, [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_CASE], true);
    }

    private static function isForbiddenFunction(string $name): bool
    {
        if (in_array($name, self::FORBIDDEN_FUNCTIONS, true)) {
            return true;
        }

        foreach (self::FORBIDDEN_FUNCTION_PREFIXES as $prefix) {
            if (str_starts_with($name, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /** @param list<array{0: int, 1: string, 2: int}|string> $tokens */
    private static function isCallbackInvocationContext(array $tokens, int $index): bool
    {
        $next = $tokens[$index + 1] ?? null;
        if ($next === '(') {
            return true;
        }

        $depth = 0;
        for ($j = $index - 1; $j >= 1; $j--) {
            $token = $tokens[$j];
            if ($token === ')' || $token === ']') {
                $depth++;

                continue;
            }
            if ($token === '(' || $token === '[') {
                if ($depth === 0) {
                    if ($token !== '(') {
                        return false;
                    }
                    $callee = $tokens[$j - 1];
                    if (is_array($callee) && in_array($callee[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
                        $calleeName = strtolower(ltrim($callee[1], '\\'));
                        $shortPos = strrpos($calleeName, '\\');
                        $short = $shortPos === false ? $calleeName : substr($calleeName, $shortPos + 1);

                        return in_array($short, self::CALLBACK_ACCEPTING_FUNCTIONS, true);
                    }

                    return false;
                }
                $depth--;
            }
        }

        return false;
    }
}
