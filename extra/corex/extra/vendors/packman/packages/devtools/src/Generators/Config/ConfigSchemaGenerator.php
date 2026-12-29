<?php

declare(strict_types=1);

namespace Packman\DevTools\Generators\Config;

use Packman\Attributes\Api;
use Packman\Config\Contracts\ConfigSection;
use Packman\Config\Data\CompileContext;
use Packman\DevTools\Internal\Config\SchemaRecordingReader;
use Packman\DevTools\Internal\Gates\GateFileWalker;
use Packman\DevTools\Internal\ProjectAutoload;
use PhpParser\Comment\Doc;
use PhpParser\Node\Arg;
use PhpParser\Node\ArrayItem;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\Cast\Array_ as ArrayCast;
use PhpParser\Node\Expr\Cast\Bool_ as BoolCast;
use PhpParser\Node\Expr\Cast\Double as FloatCast;
use PhpParser\Node\Expr\Cast\Int_ as IntCast;
use PhpParser\Node\Expr\Cast\String_ as StringCast;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\UnaryMinus;
use PhpParser\Node\Expr\UnaryPlus;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\Float_;
use PhpParser\Node\Scalar\Int_;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\Return_;
use PhpParser\NodeFinder;
use ReflectionClass;
use UnexpectedValueException;

/**
 * Builds JSON Schema Draft 2020-12 configuration schemas from package config/*.php files and ConfigSection classes.
 */
#[Api(since: '1.0')]
final class ConfigSchemaGenerator
{
    private readonly GateFileWalker $walker;

    public function __construct()
    {
        $this->walker = new GateFileWalker;
    }

    /**
     * @param  list<array{name: string, path: string}>  $packages
     * @return array{ok: bool, diagnostics: list<string>, changed: list<string>}
     */
    public function sync(string $rootPath, array $packages, bool $write): array
    {
        return ProjectAutoload::run($rootPath, fn (): array => $this->syncPackages($rootPath, $packages, $write));
    }

    /**
     * @param  list<array{name: string, path: string}>  $packages
     * @return array{ok: bool, diagnostics: list<string>, changed: list<string>}
     */
    private function syncPackages(string $rootPath, array $packages, bool $write): array
    {
        $diagnostics = [];
        $changed = [];

        foreach ($packages as $pkg) {
            $pkgDir = rtrim($rootPath, '/').'/'.trim($pkg['path'], '/');

            try {
                $schema = $this->generateForPackage($pkg['name'], $pkgDir);
            } catch (UnexpectedValueException $error) {
                $diagnostics[] = sprintf('[%s] %s', $pkg['name'], $error->getMessage());

                continue;
            }

            if ($schema === null) {
                continue;
            }

            $encoded = json_encode($schema, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n";
            $schemaFile = $pkgDir.'/resources/schemas/config.schema.json';
            $existing = is_file($schemaFile) ? file_get_contents($schemaFile) : null;

            if ($existing === $encoded) {
                continue;
            }

            if ($write) {
                $dir = dirname($schemaFile);

                if (! is_dir($dir)) {
                    mkdir($dir, 0775, true);
                }

                file_put_contents($schemaFile, $encoded);
                $changed[] = $pkg['path'].'/resources/schemas/config.schema.json';
            } else {
                $diagnostics[] = sprintf(
                    '[%s] Out-of-date config schema: %s/resources/schemas/config.schema.json (run `php bin/packman config-schema --write`).',
                    $pkg['name'],
                    $pkg['path'],
                );
            }
        }

        return [
            'ok' => $diagnostics === [],
            'diagnostics' => $diagnostics,
            'changed' => $changed,
        ];
    }

    /** @return ?array<string, mixed> */
    public function generateForPackage(string $packageName, string $packageDir): ?array
    {
        $properties = [];

        $configDir = rtrim($packageDir, '/').'/config';

        if (is_dir($configDir)) {
            $rawFiles = glob($configDir.'/*.php');
            $files = is_array($rawFiles) ? $rawFiles : [];
            sort($files, SORT_STRING);

            foreach ($files as $configFile) {
                $parsed = $this->extractSchemaFromConfigFile($configFile);

                if ($parsed !== null) {
                    $key = pathinfo($configFile, PATHINFO_FILENAME);
                    $properties[$key] = $parsed;
                }
            }
        }

        $sectionEntries = $this->extractSchemaFromSections(rtrim($packageDir, '/').'/src');

        if ($sectionEntries !== []) {
            $properties['sections'] = [
                'type' => 'object',
                'properties' => $sectionEntries,
                'additionalProperties' => false,
            ];
        }

        if ($properties === []) {
            return null;
        }

        ksort($properties, SORT_STRING);

        return [
            '$schema' => 'https://json-schema.org/draft/2020-12/schema',
            'title' => "{$packageName} configuration",
            'type' => 'object',
            'properties' => $properties,
            'additionalProperties' => false,
        ];
    }

    /** @return ?array<string, mixed> */
    private function extractSchemaFromConfigFile(string $file): ?array
    {
        $ast = $this->walker->parseAst($file);

        if ($ast === null) {
            return null;
        }

        $finder = new NodeFinder;
        /** @var ?Return_ $return */
        $return = $finder->findFirstInstanceOf($ast, Return_::class);

        if (! $return?->expr instanceof Array_) {
            return null;
        }

        return $this->arrayExprToSchema($return->expr);
    }

    /** @return array<string, mixed> */
    private function arrayExprToSchema(Array_ $array): array
    {
        if ($array->items === []) {
            return [
                'type' => ['array', 'object'],
            ];
        }

        $properties = [];
        $hasStringKeys = false;

        foreach ($array->items as $item) {
            $pattern = $this->propertyPattern($item);

            if (! $item->key instanceof String_) {
                if ($pattern !== null) {
                    throw new UnexpectedValueException('@packman-pattern-properties requires a literal section name.');
                }

                continue;
            }

            $hasStringKeys = true;
            $name = $item->key->value;

            if (isset($properties[$name]) && ($pattern !== null || isset($properties[$name]['patternProperties']))) {
                throw new UnexpectedValueException('Duplicate section with @packman-pattern-properties.');
            }
            $properties[$name] = $pattern === null
                ? $this->itemExprToSchema($item)
                : $this->namedEntriesSchema($item, $pattern);
        }

        if (! $hasStringKeys) {
            return [
                'type' => 'array',
            ];
        }

        ksort($properties, SORT_STRING);

        return [
            'type' => 'object',
            'properties' => $properties,
            'additionalProperties' => false,
        ];
    }

    /**
     * @packman-pattern-properties on a map declares its sole named entry as the object template.
     * Accept anchored identifier patterns with literal characters, ASCII classes and quantifiers
     * shared by JSON Schema and PCRE. Never infer a dynamic map from a single key alone.
     */
    private function propertyPattern(ArrayItem $item): ?string
    {
        $doc = '';
        foreach ($item->getComments() as $comment) {
            if ($comment instanceof Doc) {
                $doc .= $comment->getText()."\n";
            }
        }

        if (! str_contains($doc, '@packman-pattern-properties')) {
            return null;
        }

        if (substr_count($doc, '@packman-pattern-properties') !== 1
            || preg_match('/@packman-pattern-properties[ \t]+(\^[^~\s]+\$)[ \t]*(?=\*\/|\R)/', $doc, $match) !== 1
            || preg_match('/\A\^(?:(?:[a-zA-Z0-9_-]|\[[a-zA-Z0-9_.-]+\])(?:[+*?]|\{\d+(?:,\d*)?\})?)+\$\z/', $match[1]) !== 1
            || @preg_match('~'.$match[1].'~D', '') !== 0) {
            throw new UnexpectedValueException('Expected one @packman-pattern-properties with a valid anchored non-empty name pattern.');
        }

        return $match[1];
    }

    /** @return array<string, mixed> */
    private function namedEntriesSchema(ArrayItem $item, string $pattern): array
    {
        $map = $item->value;

        if (! $map instanceof Array_ || count($map->items) !== 1) {
            throw new UnexpectedValueException('@packman-pattern-properties requires exactly one named object template.');
        }

        $template = $map->items[0];

        if (! $template->key instanceof String_ || preg_match('~'.$pattern.'~D', $template->key->value) !== 1
            || ! $template->value instanceof Array_ || $template->value->items === []
            || $this->propertyPattern($template) !== null) {
            throw new UnexpectedValueException('@packman-pattern-properties requires a matching non-empty object template.');
        }

        $fields = [];
        foreach ($template->value->items as $field) {
            if (! $field->key instanceof String_ || isset($fields[$field->key->value])) {
                throw new UnexpectedValueException('@packman-pattern-properties requires unique literal template fields.');
            }
            $fields[$field->key->value] = true;
        }

        return [
            'type' => 'object',
            'patternProperties' => [$pattern => $this->arrayExprToSchema($template->value)],
            'additionalProperties' => false,
        ];
    }

    /** @return array<string, mixed> */
    private function itemExprToSchema(ArrayItem $item): array
    {
        $doc = $item->getDocComment()?->getText();

        if ($item->value instanceof Array_ && $item->value->items === []) {
            if (is_string($doc) && preg_match('/@var\s+array<string,\s*bool>/', $doc) === 1) {
                return [
                    'anyOf' => [
                        [
                            'type' => 'array',
                            'maxItems' => 0,
                        ],
                        [
                            'type' => 'object',
                            'additionalProperties' => [
                                'type' => 'boolean',
                            ],
                        ],
                    ],
                ];
            }
        }

        $schema = $this->exprToSchema($item->value);

        if (is_string($doc) && ($this->isNullLiteral($item->value) || $this->isEnvCall($item->value))) {
            $docOverride = $this->docTypeOverride($doc, $schema);

            if ($docOverride !== null) {
                return $docOverride;
            }
        }

        if (is_string($doc) && preg_match('/@var\s+\?[a-zA-Z]|@var\s+[^\r\n*]*\|\s*null\b|@var\s+null\s*\|/', $doc) === 1) {
            if (is_string($schema['type'] ?? null) && $schema['type'] !== 'null') {
                $schema['type'] = [$schema['type'], 'null'];
            } elseif (is_array($schema['type'] ?? null) && ! in_array('null', $schema['type'], true)) {
                $schema['type'][] = 'null';
            }
        }

        return $schema;
    }

    private function isNullLiteral(Expr $expr): bool
    {
        return $expr instanceof ConstFetch && strtolower($expr->name->toString()) === 'null';
    }

    private function isEnvCall(Expr $expr): bool
    {
        return $expr instanceof FuncCall && $expr->name instanceof Name && strtolower($expr->name->toString()) === 'env';
    }

    /**
     * @param  array<string, mixed>  $fallback
     * @return array<string, mixed>|null
     */
    private function docTypeOverride(string $doc, array $fallback): ?array
    {
        if (preg_match('/@var\s+([^\r\n*]+)/', $doc, $match) !== 1) {
            return null;
        }

        $typeExpr = trim($match[1]);
        $nullable = str_starts_with($typeExpr, '?')
            || preg_match('/(?:^|\|)\s*null\b|\bnull\s*\|/i', $typeExpr) === 1
            || (array_key_exists('default', $fallback) && $fallback['default'] === null);

        $wrapType = static fn (string $primary): string|array => $nullable ? [$primary, 'null'] : $primary;
        $withDefault = static function (array $base) use ($fallback): array {
            if (array_key_exists('default', $fallback)) {
                $base['default'] = $fallback['default'];
            }

            return $base;
        };

        if (preg_match('/\barray<\s*(?:string|array-key)\s*,\s*bool(?:ean)?\s*>/i', $typeExpr) === 1) {
            return $withDefault([
                'type' => $wrapType('object'),
                'additionalProperties' => ['type' => 'boolean'],
            ]);
        }

        if (preg_match('/\barray<\s*(?:string|array-key)\s*,/i', $typeExpr) === 1) {
            return $withDefault(['type' => $wrapType('object')]);
        }

        $outerType = $typeExpr;
        while (preg_match('/<[^<>]*>/', $outerType) === 1) {
            $outerType = (string) preg_replace('/<[^<>]*>/', '', $outerType);
        }

        if (preg_match('/\bobject\b/i', $outerType) === 1) {
            return $withDefault(['type' => $wrapType('object')]);
        }

        if (preg_match('/\b(?:list|array)\b/i', $outerType) === 1) {
            return $withDefault(['type' => $wrapType('array')]);
        }

        if (preg_match('/\bint(?:eger)?\b/i', $outerType) === 1) {
            return $withDefault(['type' => $wrapType('integer')]);
        }

        if (preg_match('/\bfloat\b/i', $outerType) === 1) {
            return $withDefault(['type' => $wrapType('number')]);
        }

        if (preg_match('/\bbool(?:ean)?\b/i', $outerType) === 1) {
            return $withDefault(['type' => $wrapType('boolean')]);
        }

        if (preg_match('/\bstring\b/i', $outerType) === 1) {
            return $withDefault(['type' => $wrapType('string')]);
        }

        return null;
    }

    /** @return array<string, mixed> */
    private function exprToSchema(Expr $expr): array
    {
        if ($expr instanceof Array_) {
            return $this->arrayExprToSchema($expr);
        }

        if ($expr instanceof String_) {
            return ['type' => 'string', 'default' => $expr->value];
        }

        if ($expr instanceof Int_) {
            return ['type' => 'integer', 'default' => $expr->value];
        }

        if ($expr instanceof Float_) {
            return ['type' => 'number', 'default' => $expr->value];
        }

        if ($expr instanceof UnaryMinus) {
            if ($expr->expr instanceof Int_) {
                return ['type' => 'integer', 'default' => -$expr->expr->value];
            }

            if ($expr->expr instanceof Float_) {
                return ['type' => 'number', 'default' => -$expr->expr->value];
            }
        }

        if ($expr instanceof UnaryPlus) {
            if ($expr->expr instanceof Int_) {
                return ['type' => 'integer', 'default' => $expr->expr->value];
            }

            if ($expr->expr instanceof Float_) {
                return ['type' => 'number', 'default' => $expr->expr->value];
            }
        }

        if ($expr instanceof BoolCast) {
            return $this->castSchema('boolean', $expr->expr, static fn (mixed $v): bool => (bool) $v);
        }

        if ($expr instanceof IntCast) {
            return $this->castSchema('integer', $expr->expr, static fn (mixed $v): int => is_numeric($v) || is_bool($v) ? (int) $v : 0);
        }

        if ($expr instanceof FloatCast) {
            return $this->castSchema('number', $expr->expr, static fn (mixed $v): float => is_numeric($v) || is_bool($v) ? (float) $v : 0.0);
        }

        if ($expr instanceof StringCast) {
            return $this->castSchema('string', $expr->expr, static fn (mixed $v): string => is_scalar($v) ? (string) $v : '');
        }

        if ($expr instanceof ArrayCast) {
            return ['type' => ['array', 'object']];
        }

        if ($expr instanceof ConstFetch) {
            $name = strtolower($expr->name->toString());

            return match ($name) {
                'true' => ['type' => 'boolean', 'default' => true],
                'false' => ['type' => 'boolean', 'default' => false],
                'null' => ['type' => ['string', 'null'], 'default' => null],
                default => ['type' => ['string', 'integer', 'number', 'boolean', 'null']],
            };
        }

        if ($expr instanceof FuncCall && $expr->name instanceof Name) {
            $fn = strtolower($expr->name->toString());

            if ($fn === 'env') {
                if (isset($expr->args[1]) && $expr->args[1] instanceof Arg) {
                    return $this->exprToSchema($expr->args[1]->value);
                }

                return [
                    'type' => ['string', 'integer', 'number', 'boolean', 'null'],
                    'default' => null,
                ];
            }
        }

        if ($expr instanceof FuncCall && $expr->name instanceof Closure && $expr->name->returnType instanceof Identifier) {
            if (strtolower($expr->name->returnType->toString()) === 'bool') {
                $inner = isset($expr->args[0]) && $expr->args[0] instanceof Arg
                    ? $this->exprToSchema($expr->args[0]->value)
                    : [];

                return array_key_exists('default', $inner) && is_bool($inner['default'])
                    ? ['type' => 'boolean', 'default' => $inner['default']]
                    : ['type' => 'boolean'];
            }
        }

        return [
            'type' => ['string', 'integer', 'number', 'boolean', 'array', 'object', 'null'],
        ];
    }

    /**
     * @param  callable(mixed): mixed  $coerce
     * @return array<string, mixed>
     */
    private function castSchema(string $jsonType, Expr $innerExpr, callable $coerce): array
    {
        $inner = $this->exprToSchema($innerExpr);
        $schema = ['type' => $jsonType];

        if (array_key_exists('default', $inner) && ($inner['default'] === null || is_scalar($inner['default']))) {
            $schema['default'] = $coerce($inner['default']);
        }

        return $schema;
    }

    /** @return array<string, mixed> */
    private function extractSchemaFromSections(string $srcDir): array
    {
        if (! is_dir($srcDir)) {
            return [];
        }

        $sectionClasses = [];
        $finder = new NodeFinder;
        foreach ($this->walker->phpFiles($srcDir) as $file) {
            $code = file_get_contents($file);

            if (! is_string($code) || ! str_contains($code, 'ConfigSection')) {
                continue;
            }

            $resolved = $this->walker->resolvedAst($file);

            if ($resolved === null) {
                continue;
            }

            /** @var list<Class_> $classes */
            $classes = $finder->findInstanceOf($resolved, Class_::class);
            foreach ($classes as $class) {
                if ($class->isAbstract()) {
                    continue;
                }

                foreach ($class->implements as $iface) {
                    if ($iface->toString() === ConfigSection::class) {
                        $fqcn = $class->namespacedName?->toString();

                        if (is_string($fqcn)) {
                            $sectionClasses[] = $fqcn;
                        }
                    }
                }
            }
        }

        $instances = [];
        foreach ($sectionClasses as $className) {
            if (! class_exists($className)) {
                continue;
            }

            $ref = new ReflectionClass($className);
            $ctor = $ref->getConstructor();

            if ($ctor !== null && $ctor->getNumberOfRequiredParameters() > 0) {
                continue;
            }

            $instance = $ref->newInstance();

            if ($instance instanceof ConfigSection) {
                $instances[] = $instance;
            }
        }

        if ($instances === []) {
            return [];
        }

        $entries = [];
        $context = new CompileContext(
            environment: 'testing',
            defaultConnection: 'sqlite',
            connections: ['sqlite'],
            userModelFallback: null,
            allowUnsafe: false,
        );
        foreach ($instances as $instance) {
            $reader = new SchemaRecordingReader($instance->key(), $context);
            $instance->compile($reader);
            foreach ($reader->schema as $path => $entry) {
                $entries[$path] = $entry;
            }
        }

        ksort($entries, SORT_STRING);

        return $entries;
    }
}
