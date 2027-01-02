<?php

declare(strict_types=1);

namespace FlexPackageReference;

use ParseError;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use Throwable;

const DIRECTORY = 'docs/packages/';
const BEGIN = '<!-- package-reference:start -->';
const END = '<!-- package-reference:end -->';

function source(string $path): string
{
    if (! is_file($path)) {
        throw new RuntimeException("Missing file: $path");
    }
    $text = file_get_contents($path);

    return $text === false ? throw new RuntimeException("Cannot read $path") : $text;
}

/** @return list<string> */
function files(string $directory, string $suffix = '.php'): array
{
    $paths = [];
    if (is_dir($directory)) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory)) as $file) {
            if ($file instanceof SplFileInfo && $file->isFile() && str_ends_with($file->getPathname(), $suffix)) {
                $paths[] = $file->getPathname();
            }
        }
    }
    sort($paths, SORT_STRING);

    return $paths;
}

/** @return list<string> */
function captures(string $pattern, string $text): array
{
    if (preg_match_all($pattern, $text, $matches) === false) {
        throw new RuntimeException(preg_last_error_msg());
    }

    return $matches[1];
}

function linkTo(string $path, string $label): string
{
    return "[`$label`](../../$path)";
}

/** @param list<string> $items */
function enumeration(array $items): string
{
    return $items === [] ? '—' : str_replace('|', '\\|', implode(', ', $items));
}

/** @param list<string> $names */
function identifiers(array $names): string
{
    return enumeration(array_map(static fn (string $name): string => "`$name`", $names));
}

/** @return array<string, list<string>> */
function testsByNamespace(): array
{
    $index = [];
    foreach (files('tests', 'Test.php') as $path) {
        foreach (array_unique(captures('~^use (Flex\\\\\w+\\\\)~m', source($path))) as $prefix) {
            $index[$prefix][] = $path;
        }
    }

    return $index;
}

/**
 * @return array<string, array{
 *     dir: string, layer: string, kind: string, prefix: string, module: ?string,
 *     providers: list<string>, requires: array<string, string>, external: list<string>
 * }>
 */
function packages(): array
{
    $packages = [];
    $paths = glob('{core,packages}/*/composer.json', GLOB_BRACE);
    if ($paths === false || $paths === []) {
        throw new RuntimeException('No package manifests');
    }
    sort($paths, SORT_STRING);
    $local = [];
    foreach ($paths as $path) {
        $slug = basename(dirname($path));
        $local["flexcms/$slug"] = $slug;
    }
    foreach ($paths as $path) {
        /** @var array{name:string, require:array<string,string>,autoload:array{'psr-4':array<string,mixed>}, extra:array{flexcms:array{layer:string,kind:string},packman?:array{module?:string},laravel?:array{providers?:list<string>}}} $manifest */
        $manifest = json_decode(source($path), true, flags: JSON_THROW_ON_ERROR);
        $dir = dirname($path);
        $slug = basename($dir);
        $extra = $manifest['extra'];
        $prefix = array_key_first($manifest['autoload']['psr-4']);
        if ($manifest['name'] !== "flexcms/$slug" || isset($packages[$slug]) || $prefix === null) {
            throw new RuntimeException("Unexpected package identity in $path");
        }
        $requires = [];
        $external = [];
        foreach ($manifest['require'] as $name => $constraint) {
            if (isset($local[$name])) {
                $requires[$local[$name]] = $constraint;
            } else {
                $external[] = "$name $constraint";
            }
        }
        ksort($requires, SORT_STRING);
        sort($external, SORT_STRING);
        $packages[$slug] = [
            'dir' => $dir,
            'layer' => $extra['flexcms']['layer'],
            'kind' => $extra['flexcms']['kind'],
            'prefix' => $prefix,
            'module' => $extra['packman']['module'] ?? null,
            'providers' => $extra['laravel']['providers'] ?? [],
            'requires' => $requires,
            'external' => $external,
        ];
    }

    return $packages;
}

/** @return list<string> */
function moduleFacts(string $dir, ?string $class): array
{
    if ($class === null) {
        return ['| Модуль Packman | — |'];
    }

    $path = "$dir/src/".basename(str_replace('\\', '/', $class)).'.php';
    $code = source($path);
    $prefix = captures("~(?:const string (?:TABLE_PREFIX|PREFIX) = |function tablePrefix\\(\\): string\\s*{\\s*return )'([^']+)'~", $code);
    $facets = captures('~extends ModuleDefinition implements ([\\w, ]+)~', $code);
    $facts = ['| Модуль Packman | '.linkTo($path, $class).' |'];
    if ($prefix !== []) {
        $facts[] = '| Префикс модуля | '.identifiers($prefix).' |';
    }
    if ($facets !== []) {
        $facts[] = '| Фасеты | '.identifiers(explode(', ', $facets[0])).' |';
    }
    $permissions = captures('~function permissions\\(\\): array\\s*{([^}]+)}~', $code);
    if ($permissions !== []) {
        $body = $permissions[0];
        if (preg_match('~return self::(\\w+);~', $body, $matches) === 1) {
            $body = captures("~const array {$matches[1]} = \\[([^]]+)\\]~", $code)[0];
        } elseif (preg_match('~array_column\\((\\w+)::cases\\(~', $body, $matches) === 1) {
            $body = source("$dir/src/Enums/{$matches[1]}.php");
        }
        $facts[] = '| Права | '.identifiers(captures("~'([^']+)'~", $body)).' |';
    }
    $events = captures("~'publishes'\\s*=>\\s*\\[([^]]+)\\]~", $code);
    if ($events !== []) {
        $names = [];
        foreach (captures('~(\w+)::class~', $events[0]) as $event) {
            $eventSource = source("$dir/src/Events/$event.php");
            $declared = captures("~#\\[StoredEvent\\((?:{$event}::\\w+|'([^']+)')~", $eventSource)[0];
            $name = $declared !== '' ? $declared : captures("~CONTRACT_NAME = '([^']+)'~", $eventSource)[0];
            $version = preg_match("~#\\[StoredEvent\\([^,]+,\\s*(?:{$event}::(\\w+)|(\\d+))\\s*\\)\\]~", $eventSource, $verMatch) === 1
                ? (($verMatch[2] ?? '') !== '' ? $verMatch[2] : (captures("~{$verMatch[1]} = (\\d+)~", $eventSource)[0] ?? '1'))
                : (captures('~CONTRACT_VERSION = (\\d+)~', $eventSource)[0] ?? '1');
            $names[] = $name.'.v'.$version;
        }
        $facts[] = '| Публикует | '.identifiers($names).' |';
        $facts[] = '| Обработчики | '.identifiers(captures('~=> (\\w+)::class~', captures("~'consumers'\\s*=>\\s*\\[([^]]+)\\]~", $code)[0] ?? '')).' |';
    }
    preg_match_all("~'method' => '([A-Z]+)',\\s*'uri' => '([^']+)'~", $code, $routes, PREG_SET_ORDER);
    foreach ($routes as $route) {
        $facts[] = "| Маршрут модуля | `{$route[1]} {$route[2]}` |";
    }

    return $facts;
}

function operationRow(string $path, string $code): string
{
    $id = captures("~const string OPERATION_ID = '([^']+)'~", $code);
    $permission = captures("~#\\[RequiresPermission\\('([^']+)'~", $code);
    $rest = preg_match("~#\\[ExposeRest\\(method: HttpMethod::(\\w+), path: '([^']+)', version: '([^']+)'~", $code, $matches) === 1
        ? "`{$matches[3]}` · `{$matches[1]} {$matches[2]}`"
        : '—';
    $mcp = str_contains($code, '#[ExposeMcp(') ? 'да' : '—';

    return '| '.linkTo($path, $id[0] ?? basename($path))." | $rest | $mcp | ".identifiers($permission).' |';
}

/** @return list<string> */
function sourceFacts(string $dir): array
{
    $contracts = $config = $operations = $commands = $events = $blocks = [];
    foreach (files("$dir/config") as $path) {
        $config[] = linkTo($path, basename($path));
    }
    foreach (files("$dir/src") as $path) {
        $code = source($path);
        if (! str_contains($path, '/Internal/') && preg_match('~^interface (\\w+)~m', $code, $matches) === 1) {
            $group = explode('/', substr($path, strlen("$dir/src/")))[0];
            $contracts[str_ends_with($group, '.php') ? 'src' : $group][] = linkTo($path, $matches[1]);
        }
        if (preg_match('~implements [^\\n{]*\\bConfigSection\\b~', $code) === 1) {
            $keys = captures("~function key\\(\\): string\\s*{\\s*return '([^']+)'~", $code);
            $config[] = linkTo($path, $keys[0] ?? basename($path));
        }
        if (preg_match('~^#\\[Operation\\(~m', $code) === 1) {
            $operations[] = operationRow($path, $code);
        }
        if (str_contains($path, '/Events/') && ! str_contains($path, '/Internal/')) {
            $events[] = linkTo($path, basename($path, '.php'));
        }
        foreach (captures("~[\\$]signature\\s*=\\s*'([a-z0-9:-]+)~", $code) as $command) {
            $commands[] = linkTo($path, $command);
        }
    }
    foreach (files("$dir/blocks", '/Definition.php') as $path) {
        $blocks[] = linkTo($path, basename(dirname($path)));
    }
    $rows = [];
    foreach (['Конфигурация' => $config, 'Файлы Events' => $events, 'Artisan' => $commands, 'Блоки' => $blocks] as $label => $links) {
        if ($links !== []) {
            $rows[] = "| $label | ".enumeration($links).' |';
        }
    }
    if ($operations !== []) {
        array_push($rows, '', '### Операции', '', '| ID | ExposeRest | ExposeMcp | RequiresPermission |', '| --- | --- | --- | --- |', ...$operations);
    }
    if ($contracts !== []) {
        array_push($rows, '', '### Интерфейсы', '');
        foreach ($contracts as $group => $links) {
            $rows[] = "- `$group` · ".enumeration($links);
        }
    }

    return $rows;
}

/** @return list<string> */
function migrations(string $dir): array
{
    $base = "$dir/database/migrations";
    $rows = [];
    foreach (files($base) as $path) {
        $code = source($path);
        $tables = captures("~(?:->create\\(\\s*'|CREATE\\s+TABLE\\s+(?:IF NOT EXISTS\\s+)?)([a-z_][a-z0-9_]*)(?='|\\s*\\()~i", $code);
        if (str_contains($code, '->create($table,')) {
            array_push($tables, ...captures("~[\\$]table\\s*=\\s*'([a-z_][a-z0-9_]*)';~", $code));
        }
        $rows[] = '| '.linkTo($path, substr($path, strlen($base) + 1)).' | '.identifiers($tables).' |';
    }

    return $rows === [] ? ['Миграций в пакете нет.'] : ['| Миграция | Создаваемые таблицы |', '| --- | --- |', ...$rows];
}

/** @param list<string> $tests */
function testLinks(array $tests): string
{
    sort($tests, SORT_STRING);
    if ($tests === []) {
        return 'Прямых связей с тестами не найдено.';
    }
    $links = array_map(static fn (string $path): string => '- '.linkTo($path, $path), $tests);

    return "<details>\n<summary>Связанные тесты (".count($links).")</summary>\n\n".implode("\n", $links)."\n\n</details>";
}

/** @param list<string> $lines */
function refresh(string $file, array $lines, bool $check): bool
{
    $old = source($file);
    if (substr_count($old, BEGIN) !== 1 || substr_count($old, END) !== 1 || ! str_contains(explode(BEGIN, $old)[1], END)) {
        throw new RuntimeException("Invalid package-reference markers in $file");
    }
    [$intro, $after] = explode(BEGIN, $old);
    foreach (captures('~```php\\n(.*?)\\n```~s', $intro) as $snippet) {
        try {
            if (count(token_get_all("<?php\n".$snippet, TOKEN_PARSE)) < 2) {
                throw new RuntimeException("Empty PHP example in $file");
            }
        } catch (ParseError $error) {
            throw new RuntimeException("Invalid PHP example in $file: ".$error->getMessage(), previous: $error);
        }
    }
    $updated = $intro.BEGIN."\n\n".implode("\n", $lines)."\n\n".END.explode(END, $after)[1];
    if ($old === $updated) {
        return true;
    }
    if ($check) {
        fwrite(STDERR, "Outdated package reference: $file\n");

        return false;
    }
    if (file_put_contents($file, $updated) === false) {
        throw new RuntimeException("Cannot update $file");
    }

    return true;
}

function generate(bool $check): bool
{
    $packages = packages();
    $tests = testsByNamespace();
    $valid = true;
    $index = [];
    $dependents = [];
    foreach ($packages as $slug => $package) {
        foreach (array_keys($package['requires']) as $required) {
            $dependents[$required][] = "[$slug]($slug.md)";
        }
    }
    foreach ($packages as $slug => $package) {
        $dir = $package['dir'];
        $file = DIRECTORY.$slug.'.md';
        $heading = captures('~^# (.+)$~m', source($file));
        if (count($heading) !== 1) {
            throw new RuntimeException("Expected one title in $file");
        }
        $index[$package['layer']][] = "| [`$dir`]($slug.md) | ".$heading[0].' |';
        $providers = [];
        foreach ($package['providers'] as $class) {
            $path = "$dir/src/".str_replace('\\', '/', substr($class, strlen($package['prefix']))).'.php';
            $providers[] = linkTo($path, $class);
        }
        $requires = [];
        foreach ($package['requires'] as $required => $constraint) {
            $requires[] = "[$required]($required.md) `$constraint`";
        }
        $lines = [
            '## Сведения из кода',
            '',
            '| Что искать | Где смотреть |',
            '| --- | --- |',
            '| Composer | '.linkTo("$dir/composer.json", "flexcms/$slug")." · `{$package['layer']}` · `{$package['kind']}` |",
            '| Провайдеры Laravel | '.enumeration($providers).' |',
            ...moduleFacts($dir, $package['module']),
            '| Зависит от | '.enumeration($requires).' |',
            '| Нужен пакетам | '.enumeration($dependents[$slug] ?? []).' |',
            '| Остальные требования | '.identifiers($package['external']).' |',
            ...sourceFacts($dir),
            '',
            '### Хранение данных',
            '',
            ...migrations($dir),
            '',
            testLinks([...files("$dir/tests", 'Test.php'), ...($tests[$package['prefix']] ?? [])]),
        ];
        $valid = refresh($file, $lines, $check) && $valid;
    }
    $lines = ['## Пакеты по слоям'];
    foreach (['foundation', 'platform', 'cms'] as $layer) {
        array_push($lines, '', "### `$layer`", '', '| Пакет | Назначение |', '| --- | --- |', ...$index[$layer]);
    }
    $valid = refresh(DIRECTORY.'README.md', $lines, $check) && $valid;
    foreach (files(DIRECTORY, '.md') as $file) {
        if ($file !== DIRECTORY.'README.md' && ! isset($packages[basename($file, '.md')])) {
            throw new RuntimeException("Unexpected package document: $file");
        }
        foreach (captures('~\\]\\(([^)#]+)\\)~', source($file)) as $target) {
            if (! file_exists(DIRECTORY.$target)) {
                throw new RuntimeException("Broken link in $file: $target");
            }
        }
    }

    return $valid;
}

if (! isset($argc, $argv) || $argc > 2 || ($argc === 2 && $argv[1] !== '--check')) {
    fwrite(STDERR, "Usage: php tools/qa/package-reference.php [--check]\n");
    exit(2);
}
try {
    chdir(dirname(__DIR__, 2));
    if (! generate($argc === 2)) {
        exit(1);
    }
    echo "Package reference is up to date.\n";
} catch (Throwable $exception) {
    fwrite(STDERR, $exception->getMessage()."\n");
    exit(1);
}
