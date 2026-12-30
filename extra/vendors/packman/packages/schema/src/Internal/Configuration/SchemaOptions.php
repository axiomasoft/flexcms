<?php

declare(strict_types=1);

namespace Packman\Schema\Internal\Configuration;

use Override;
use Packman\Attributes\Internal;
use Packman\Config\Contracts\OptionsFactory;
use Packman\Config\Data\TablePrefix;
use Packman\Config\Laravel\ConfigurationValidator;

/** Compiled configuration options for `axiomasoft/packman-schema`. */
#[Internal]
final readonly class SchemaOptions implements OptionsFactory
{
    public const string DEFAULT_PREREQUISITE_SET = 'axiomasoft/packman-modules:tenant';

    public const string DEFAULT_PREREQUISITE_TABLE = 'mod_records';

    public const string DEFAULT_BASELINE_PATTERN = '/^2026_10_01_(\d{2})\d{4}_/';

    public function __construct(
        public ?string $connection = null,
        public string $tablePrefix = 'pmn_',
        public ?string $modulePrerequisiteSet = self::DEFAULT_PREREQUISITE_SET,
        public string $modulePrerequisiteTable = self::DEFAULT_PREREQUISITE_TABLE,
        public string $baselinePattern = self::DEFAULT_BASELINE_PATTERN,
        public bool $autoLoadMigrations = true,
    ) {}

    /** @param  array<array-key, mixed>  $config */
    #[Override]
    public static function fromArray(array $config, string $path = 'packman.schema'): self
    {
        $violations = new ConfigurationValidator;

        $rawConnection = $config['connection'] ?? null;
        $connection = is_string($rawConnection) && $rawConnection !== '' ? $rawConnection : null;

        if ($rawConnection !== null && ! is_string($rawConnection)) {
            $violations->add(path: 'connection', message: 'must be a non-empty string or null');
        }

        $tablePrefix = 'pmn_';

        if (array_key_exists('table_prefix', $config) && $config['table_prefix'] !== null) {
            $tablePrefix = TablePrefix::fromArrayValue($config['table_prefix'], $path.'.table_prefix')->value();
        }

        $rawPrerequisiteSet = array_key_exists('module_prerequisite_set', $config)
            ? $config['module_prerequisite_set']
            : self::DEFAULT_PREREQUISITE_SET;
        $prerequisiteSet = null;

        if ($rawPrerequisiteSet !== null && $rawPrerequisiteSet !== '') {
            if (is_string($rawPrerequisiteSet)) {
                $prerequisiteSet = $rawPrerequisiteSet;
            } else {
                $violations->add(path: 'module_prerequisite_set', message: 'must be a non-empty string or null');
            }
        }

        $rawPrerequisiteTable = $config['module_prerequisite_table'] ?? self::DEFAULT_PREREQUISITE_TABLE;
        $prerequisiteTable = self::DEFAULT_PREREQUISITE_TABLE;

        if (is_string($rawPrerequisiteTable) && strlen($rawPrerequisiteTable) <= 63 && preg_match('/\A[a-z_][a-z0-9_]*\z/', $rawPrerequisiteTable) === 1) {
            $prerequisiteTable = $rawPrerequisiteTable;
        } else {
            $violations->add(path: 'module_prerequisite_table', message: 'must be a valid lowercase SQL identifier matching ^[a-z_][a-z0-9_]*$');
        }

        $rawBaselinePattern = $config['baseline_pattern'] ?? self::DEFAULT_BASELINE_PATTERN;
        $baselinePattern = self::DEFAULT_BASELINE_PATTERN;

        if (is_string($rawBaselinePattern) && $rawBaselinePattern !== '' && @preg_match($rawBaselinePattern, '') !== false) {
            $baselinePattern = $rawBaselinePattern;
        } else {
            $violations->add(path: 'baseline_pattern', message: 'must be a valid non-empty PCRE pattern');
        }

        $rawAutoLoad = $config['auto_load_migrations'] ?? true;
        $autoLoadMigrations = true;

        if (is_bool($rawAutoLoad)) {
            $autoLoadMigrations = $rawAutoLoad;
        } else {
            $violations->add(path: 'auto_load_migrations', message: 'must be a boolean');
        }

        $violations->failIfAny();

        return new self(
            connection: $connection,
            tablePrefix: $tablePrefix,
            modulePrerequisiteSet: $prerequisiteSet,
            modulePrerequisiteTable: $prerequisiteTable,
            baselinePattern: $baselinePattern,
            autoLoadMigrations: $autoLoadMigrations,
        );
    }
}
