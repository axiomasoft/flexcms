<?php

declare(strict_types=1);

namespace Chatom\Spaces\Internal\Console;

use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Data\IdStrategySettings;
use Chatom\Configuration\Exceptions\FrozenDefinitionException;
use Chatom\Members\Models\ChannelMember;
use Chatom\Mentions\Models\Mention;
use Chatom\Messages\Models\Message;
use Chatom\Pins\Models\Pin;
use Chatom\Plugins\Internal\PluginContributions;
use Chatom\Reactions\Models\Reaction;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Models\Concerns\HasChatomSpace;
use Chatom\Spaces\Space;
use Illuminate\Console\Command;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Str;
use Packman\Attributes\Internal;
use ReflectionClass;
use RuntimeException;
use Throwable;

/**
 * Scaffolds a chat space: a consumer-owned ChatSpaceProvider class
 * plus the CONCRETE per-space models its tables need. The provider goes to
 * app/Chatom/Spaces and the models to app/Chatom/Models, both from stubs, so the
 * consumer immediately has thin classes to edit (feature flags, casts, hooks) —
 * never a runtime $table footgun.
 *
 * All target paths are preflighted for collisions before any byte or directory is
 * written, and file writes use atomic sibling temp files with full rollback on error.
 */
#[Internal]
final class MakeSpaceCommand extends Command
{
    protected $signature = 'chatom:make-space
        {name : The space id (snake/kebab), e.g. crm_tasks}
        {--host= : The host model FQCN this chat embeds into}
        {--prefix= : Table name prefix (defaults to <name>_chat)}
        {--no-members : Generate a member-less space (no members model)}
        {--id= : Primary key strategy for this space (uuid7|ulid|bigint)}
        {--entities-only : Generate only the missing per-space models of an existing space (no provider)}
        {--force : Overwrite files that already exist}';

    protected $description = 'Scaffold a chatom space provider plus its per-space models';

    /**
     * Model key (as in chatom.models and Space::models()) => [class suffix, base model class, table key].
     * The member-less flag drops the member entity; contributed entities sit between reactions and pins.
     *
     * @var array<string, array{0: string, 1: class-string, 2: string}>
     */
    private const array ENTITIES = [
        'channel' => ['Channel', Channel::class, 'channels'],
        'member' => ['Member', ChannelMember::class, 'members'],
        'message' => ['Message', Message::class, 'messages'],
        'reaction' => ['Reaction', Reaction::class, 'reactions'],
        'pin' => ['Pin', Pin::class, 'pins'],
        'mention' => ['Mention', Mention::class, 'mentions'],
    ];

    public function __construct(
        private readonly IdStrategySettings $ids,
        private readonly Filesystem $files,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        /** @var string $rawName */
        $rawName = $this->argument('name');
        $id = Str::snake(Str::lower($rawName));
        $studly = Str::studly($id);

        $prefix = $this->resolvePrefix(id: $id);
        $withMembers = ! $this->option('no-members');
        $force = $this->option('force') === true;
        $entitiesOnly = $this->option('entities-only') === true;

        $entities = $this->entitiesFor(withMembers: $withMembers);

        if ($entitiesOnly) {
            $space = $this->existingSpace(id: $id);

            if (! $space instanceof Space) {
                $this->components->error("Space [{$id}] is not registered; --entities-only scaffolds models of an existing space. Run without it to scaffold a new one.");

                return self::FAILURE;
            }

            $entities = array_values(array_filter($entities, fn (string $entity): bool => ! $this->isSpaceBound(space: $space, entity: $entity)));

            if ($entities === []) {
                $this->components->info("Space [{$id}] already binds a model of its own for every entity.");

                return self::SUCCESS;
            }
        }

        $plan = $this->planScaffold(
            studly: $studly,
            id: $id,
            prefix: $prefix,
            withMembers: $withMembers,
            entities: $entities,
            force: $force,
            entitiesOnly: $entitiesOnly,
        );

        if ($plan === null) {
            return self::FAILURE;
        }

        [$plannedFiles, $keptModels, $models] = $plan;

        $this->commitPlannedFiles($plannedFiles);

        foreach ($keptModels as $keptLabel) {
            $this->components->twoColumnDetail($keptLabel, '<fg=yellow>exists, kept</>');
        }

        foreach ($plannedFiles as $item) {
            $this->components->task($item['label']);
        }

        if ($entitiesOnly) {
            $this->printEntityNextSteps(id: $id, models: $models);

            return self::SUCCESS;
        }

        $this->printNextSteps(studly: $studly, id: $id);

        return self::SUCCESS;
    }

    /**
     * Preflights every target path before writing a single byte or creating a directory.
     *
     * @param  list<string>  $entities
     * @return array{0: list<array{path: string, content: string, label: string}>, 1: list<string>, 2: array<string, string>}|null
     */
    private function planScaffold(
        string $studly,
        string $id,
        string $prefix,
        bool $withMembers,
        array $entities,
        bool $force,
        bool $entitiesOnly,
    ): ?array {
        $modelNamespace = 'App\\Chatom\\Models';
        $modelDirectory = app_path('Chatom/Models');
        $modelStub = $this->files->get($this->stubPath('space-model'));
        $entityMap = $this->entities();

        /** @var list<array{path: string, content: string, label: string}> $planned */
        $planned = [];
        /** @var list<string> $kept */
        $kept = [];
        /** @var array<string, string> $modelMap */
        $modelMap = [];

        foreach ($entities as $entity) {
            [$suffix, $baseModel, $table] = $entityMap[$entity];
            $class = "{$studly}{$suffix}";
            $path = "{$modelDirectory}/{$class}.php";

            if ($entitiesOnly && ! $force && $this->files->exists($path)) {
                $kept[] = "Model app/Chatom/Models/{$class}.php";
                $modelMap[$entity] = "{$modelNamespace}\\{$class}";

                continue;
            }

            if (! $force && $this->files->exists($path)) {
                $this->components->error("Model [{$modelNamespace}\\{$class}] already exists. Pass --force to overwrite.");

                return null;
            }

            $planned[] = [
                'path' => $path,
                'content' => $this->renderModel(
                    stub: $modelStub,
                    namespace: $modelNamespace,
                    class: $class,
                    baseModel: $baseModel,
                    space: $id,
                    entity: $table,
                ),
                'label' => "Model app/Chatom/Models/{$class}.php",
            ];
            $modelMap[$entity] = "{$modelNamespace}\\{$class}";
        }

        if (! $entitiesOnly) {
            $providerNamespace = 'App\\Chatom\\Spaces';
            $providerClass = "{$studly}ChatSpace";
            $providerDirectory = app_path('Chatom/Spaces');
            $providerPath = "{$providerDirectory}/{$providerClass}.php";

            if (! $force && $this->files->exists($providerPath)) {
                $this->components->error("Space provider [{$providerNamespace}\\{$providerClass}] already exists. Pass --force to overwrite.");

                return null;
            }

            $planned[] = [
                'path' => $providerPath,
                'content' => $this->renderProvider(
                    namespace: $providerNamespace,
                    class: $providerClass,
                    id: $id,
                    prefix: $prefix,
                    withMembers: $withMembers,
                    modelMap: $modelMap,
                ),
                'label' => "Space provider app/Chatom/Spaces/{$providerClass}.php",
            ];
        }

        return [$planned, $kept, $modelMap];
    }

    /**
     * Atomically writes every planned file via sibling temporary files and rolls back all changes on failure.
     *
     * @param  list<array{path: string, content: string, label: string}>  $planned
     */
    private function commitPlannedFiles(array $planned): void
    {
        if ($planned === []) {
            return;
        }

        /** @var array<string, string> $backups */
        $backups = [];
        /** @var list<string> $createdFiles */
        $createdFiles = [];
        /** @var list<string> $createdDirs */
        $createdDirs = [];
        /** @var array<string, string> $staged */
        $staged = [];

        try {
            foreach ($planned as $item) {
                $path = $item['path'];
                $this->ensureParentDirectories(dirname($path), $createdDirs);

                if ($this->files->exists($path)) {
                    $backups[$path] = $this->files->get($path);
                }

                $tmpPath = $path.'.tmp.'.bin2hex(random_bytes(6));
                $staged[$path] = $tmpPath;
                $this->files->put($tmpPath, $item['content']);
            }

            foreach ($staged as $path => $tmpPath) {
                if (! $this->files->move($tmpPath, $path)) {
                    throw new RuntimeException("Unable to move staged scaffold file into [{$path}].");
                }
                unset($staged[$path]);

                if (! array_key_exists($path, $backups)) {
                    $createdFiles[] = $path;
                }
            }
        } catch (Throwable $exception) {
            foreach ($staged as $tmpPath) {
                if ($this->files->exists($tmpPath)) {
                    $this->files->delete($tmpPath);
                }
            }

            foreach ($createdFiles as $created) {
                if ($this->files->exists($created)) {
                    $this->files->delete($created);
                }
            }

            foreach ($backups as $backupPath => $original) {
                $this->files->put($backupPath, $original);
            }

            foreach (array_reverse($createdDirs) as $dir) {
                if ($this->files->isDirectory($dir) && $this->files->files($dir) === [] && $this->files->directories($dir) === []) {
                    $this->files->deleteDirectory($dir);
                }
            }

            throw $exception;
        }
    }

    /**
     * @param  list<string>  $createdDirs
     */
    private function ensureParentDirectories(string $directory, array &$createdDirs): void
    {
        $missing = [];
        $cursor = $directory;

        while ($cursor !== '' && $cursor !== dirname($cursor) && ! $this->files->isDirectory($cursor)) {
            $missing[] = $cursor;
            $cursor = dirname($cursor);
        }

        foreach (array_reverse($missing) as $dir) {
            $this->files->makeDirectory($dir, 0755, true, true);
            if (! in_array($dir, $createdDirs, true)) {
                $createdDirs[] = $dir;
            }
        }
    }

    private function resolvePrefix(string $id): string
    {
        /** @var string|null $prefix */
        $prefix = $this->option('prefix');

        return $prefix !== null && $prefix !== ''
            ? Str::snake($prefix)
            : "{$id}_chat";
    }

    private function existingSpace(string $id): ?Space
    {
        $spaces = resolve(SpaceDefinitions::class);

        return $spaces->has(SpaceId::from($id)) ? $spaces->get(SpaceId::from($id)) : null;
    }

    /**
     * Whether the space already binds a per-space model for the entity (a class with HasChatomSpace). A global default
     * model, which the compiled space falls back to, writes to the default tables and is not a binding.
     */
    private function isSpaceBound(Space $space, string $entity): bool
    {
        if ($entity === 'member' && ! $space->featureEnabled('members')) {
            return true;
        }

        try {
            $class = $space->model($entity);
        } catch (FrozenDefinitionException) {
            return false;
        }

        return in_array(HasChatomSpace::class, class_uses_recursive($class), true);
    }

    /** @return array<string, array{0: string, 1: class-string, 2: string}> */
    private function entities(): array
    {
        // A contributed entity is keyed by its model key; its table key is the base model's declared chatomEntity.
        $contributed = [];
        foreach (resolve(PluginContributions::class)->spaceEntities() as $key => [$suffix, $model]) {
            $table = new ReflectionClass($model)->getDefaultProperties()['chatomEntity'] ?? null;
            $contributed[$key] = [$suffix, $model, is_string($table) && $table !== '' ? $table : $key];
        }

        return array_slice(self::ENTITIES, 0, 4, true) + $contributed + array_slice(self::ENTITIES, 4, null, true);
    }

    /** @return list<string> */
    private function entitiesFor(bool $withMembers): array
    {
        $keys = array_keys($this->entities());

        if ($withMembers) {
            return $keys;
        }

        return array_values(array_filter($keys, static fn (string $key): bool => $key !== 'member'));
    }

    private function renderModel(
        string $stub,
        string $namespace,
        string $class,
        string $baseModel,
        string $space,
        string $entity,
    ): string {
        return str_replace(
            ['{{ namespace }}', '{{ class }}', '{{ baseModel }}', '{{ baseClass }}', '{{ space }}', '{{ entity }}'],
            [$namespace, $class, ltrim($baseModel, '\\'), class_basename($baseModel), $space, $entity],
            $stub,
        );
    }

    /**
     * @param  array<string, string>  $modelMap
     */
    private function renderProvider(
        string $namespace,
        string $class,
        string $id,
        string $prefix,
        bool $withMembers,
        array $modelMap,
    ): string {
        $stub = $this->files->get($this->stubPath('chat-space-provider'));

        $idStrategy = $this->resolveIdStrategy();
        $hostOption = $this->option('host');
        $host = is_string($hostOption) && $hostOption !== ''
            ? PHP_EOL.'            ->host(\\'.ltrim($hostOption, '\\').'::class)'
            : '';
        $members = $withMembers ? '' : PHP_EOL.'            ->withoutMembers()';

        return str_replace(
            ['{{ namespace }}', '{{ class }}', '{{ id }}', '{{ prefix }}', '{{ id_strategy }}', '{{ host }}', '{{ models }}', '{{ members }}'],
            [$namespace, $class, $id, $prefix, $idStrategy, $host, $this->renderModelMap(map: $modelMap), $members],
            $stub,
        );
    }

    /**
     * @param  array<string, string>  $map
     */
    private function renderModelMap(array $map): string
    {
        $lines = [];

        foreach ($map as $entity => $class) {
            $lines[] = "                '{$entity}' => \\{$class}::class,";
        }

        return implode(PHP_EOL, $lines);
    }

    private function resolveIdStrategy(): string
    {
        /** @var string|null $id */
        $id = $this->option('id');

        return $id !== null && $id !== ''
            ? $id
            : $this->ids->default->value;
    }

    private function printNextSteps(string $studly, string $id): void
    {
        $providerFqcn = "App\\Chatom\\Spaces\\{$studly}ChatSpace";

        $this->newLine();
        $this->components->info("Space [{$id}] scaffolded.");
        $this->line('Next steps:');
        $this->line("  1. Register the provider in <info>config/chatom.php</info> under 'spaces':");
        $this->line("         \\{$providerFqcn}::class,");
        $this->line('  2. Edit the provider: feature flags, fill/present hooks, pipes.');
        $this->line("  3. Generate the tables: <info>php artisan chatom:schema:sync --space={$id}</info>");
        $this->line('  4. Add your custom domain columns in your own follow-up migration.');
    }

    /**
     * @param  array<string, string>  $models
     */
    private function printEntityNextSteps(string $id, array $models): void
    {
        $this->newLine();
        $this->components->info("Entity models for space [{$id}] scaffolded.");
        $this->line('Next steps:');
        $this->line('  1. Bind the models you need in the space provider (or in the models config your space owner declares):');

        foreach ($models as $entity => $class) {
            $this->line("         '{$entity}' => \\{$class}::class,");
        }

        $this->line('  2. Turn the matching features on in the config your space owner declares — tables are not touched here.');
    }

    private function stubPath(string $name): string
    {
        return __DIR__."/../../../../stubs/space/{$name}.stub";
    }
}
