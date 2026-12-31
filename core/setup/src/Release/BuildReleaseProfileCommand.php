<?php

declare(strict_types=1);

namespace Flex\Setup\Release;

use Flex\Foundation\Modules\Compiler\ModuleCompiler;
use Flex\Foundation\Modules\Discovery\ModuleDiscoverer;
use Flex\Schema\Exceptions\SchemaException;
use Flex\Schema\Exceptions\SchemaPlanException;
use Flex\Trust\Verify\CanonicalJson as Json;
use Illuminate\Console\Command;
use Illuminate\Filesystem\Filesystem;

/** Release build step. Its databases are used up: they end with the complete schema of the release. */
final class BuildReleaseProfileCommand extends Command
{
    private const string APPROVALS = 'config/platform/approved-compatibility.json';

    protected $signature = 'flex:release:profile {release : Id of the release} {--profile=cms : Edition the release ships as} {--output= : Directory for the three files (defaults to bootstrap/)} {--json : Emit a machine-readable result}';

    protected $description = 'Record the schema on two empty databases and write the release profile that the signed manifest pins.';

    public function handle(RecordSchema $schema, ModuleDiscoverer $discoverer, ModuleCompiler $compiler, Filesystem $files): int
    {
        $release = trim($this->argument('release'));
        $profile = trim((string) $this->option('profile'));
        try {
            if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/D', $release) !== 1 || preg_match('/^[a-z][a-z0-9-]{0,31}$/D', $profile) !== 1) {
                throw new SchemaPlanException('invalid_release', 'Invalid release id or profile name.');
            }
            $output = $this->option('output');
            $directory = is_string($output) && $output !== '' ? $output : $this->laravel->bootstrapPath();
            $lock = hash_file('sha256', $this->laravel->basePath('composer.lock'));
            if ($lock === false) {
                throw new SchemaPlanException('lock_missing', 'composer.lock cannot be read.');
            }
            $map = json_encode($schema->handle($profile, $release, $lock, $this->approvals()), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

            $modules = [];
            foreach ($compiler->compile($discoverer->discover())->modules as $module) {
                $modules[$module->name] = $module->class;
            }
            ksort($modules, SORT_STRING);
            $plan = Json::encode([
                'format' => 'release-profile.v1',
                'profile' => $profile,
                'release' => ['id' => $release],
                'lock' => $lock,
                'schemaMap' => hash('sha256', $map),
                'providers' => require $this->laravel->basePath('bootstrap/providers.php'),
                'modules' => $modules,
            ]);
            foreach ([ReleaseProfile::SCHEMA_MAP_FILE => $map, ReleaseProfile::REGISTRY_FILE => Json::encode($modules), ReleaseProfile::FILE => $plan] as $path => $bytes) {
                $files->replace($directory.'/'.$path, $bytes, 0644);
            }
        } catch (SchemaException $error) {
            $this->option('json') === true
                ? $this->line(json_encode(['ok' => false, 'error' => $error->errorCode, 'message' => $error->getMessage(), 'context' => $error->context], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES))
                : $this->error($error->getMessage().($error->context === [] ? '' : PHP_EOL.json_encode($error->context, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)));

            return self::FAILURE;
        }

        $digest = hash('sha256', $plan);
        if ($this->option('json') === true) {
            $this->line(json_encode(['ok' => true, 'release' => $release, 'profile' => $profile, 'digest' => $digest, 'modules' => count($modules), 'omittedSets' => $schema->omitted()], JSON_THROW_ON_ERROR));
        } else {
            $this->info("Release profile {$profile}/{$release} written. PROFILE_PLAN_SHA256={$digest}");
            if ($schema->omitted() !== []) {
                $this->warn('Not part of this release, because central modules cannot be registered yet: '.implode(', ', $schema->omitted()));
            }
        }

        return self::SUCCESS;
    }

    /** @return array<string, array{sha256: string, codes: list<string>}> */
    private function approvals(): array
    {
        $raw = @file_get_contents($this->laravel->basePath(self::APPROVALS));
        $data = is_string($raw) ? json_decode($raw, true) : [];
        $approvals = [];
        foreach (is_array($data) ? $data : [null] as $migration => $entry) {
            if (! is_array($entry) || ! is_string($entry['sha256'] ?? null) || ! is_array($entry['codes'] ?? null)) {
                throw new SchemaPlanException('approvals_invalid', self::APPROVALS.' is not a valid approvals file.');
            }
            $approvals[(string) $migration] = ['sha256' => $entry['sha256'], 'codes' => array_values(array_filter($entry['codes'], is_string(...)))];
        }

        return $approvals;
    }
}
