<?php

declare(strict_types=1);

namespace Chatom\Testkit;

use Chatom\Testkit\Internal\Contracts\ContractFiles;
use FilesystemIterator;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Schema;
use Opis\JsonSchema\Uri;
use Opis\JsonSchema\Validator;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use stdClass;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final class ContractSchema
{
    public static function assert(string $schemaName, mixed $payload): void
    {
        self::assertFile(ContractFiles::schema($schemaName), $payload);
    }

    public static function assertFile(string $path, mixed $payload): void
    {
        self::assertDefinition(json_decode((string) file_get_contents($path), false, flags: JSON_THROW_ON_ERROR), $payload, basename($path));
    }

    public static function assertDefinition(mixed $schema, mixed $payload, string $label = 'response', ?stdClass $document = null): void
    {
        $validator = self::validator();

        if ($document instanceof stdClass) {
            $document = clone $document;
            $id = 'urn:chatom:testkit:openapi:'.hash('sha256', json_encode($document, JSON_THROW_ON_ERROR));
            $document->{'$id'} = $id;
            ($validator->loader()->resolver() ?? throw new RuntimeException('Schema resolver is missing.'))->registerRaw($document);
            $rewrite = function (mixed $value) use (&$rewrite, $id): mixed {
                if ($value instanceof stdClass) {
                    $value = clone $value;
                    foreach (get_object_vars($value) as $key => $child) {
                        $value->{$key} = $key === '$ref' && is_string($child) && str_starts_with($child, '#/')
                            ? $id.$child : $rewrite($child);
                    }
                } elseif (is_array($value)) {
                    $value = array_map($rewrite, $value);
                }

                return $value;
            };
            $schema = $rewrite($schema);
        }

        if (! is_bool($schema) && ! is_object($schema) && ! is_string($schema)) {
            throw new RuntimeException($label.': invalid schema definition');
        }
        $data = json_decode(json_encode($payload, JSON_THROW_ON_ERROR), false);
        $result = $validator->validate($data, $schema);

        if ($result->isValid()) {
            return;
        }

        throw new RuntimeException($label.': '.json_encode((new ErrorFormatter)->format($result->error() ?? throw new RuntimeException('Schema validation failed without an error.')), JSON_THROW_ON_ERROR));
    }

    /** Published schemas stay open; producers must only emit declared object fields. */
    public static function assertNoUndeclared(string $schema, mixed $payload): void
    {
        $validator = self::validator();
        $definition = json_decode((string) file_get_contents($schema), false, flags: JSON_THROW_ON_ERROR);
        $data = json_decode(json_encode($payload, JSON_THROW_ON_ERROR), false);

        if (! $definition instanceof stdClass) {
            throw new RuntimeException('Producer schema must be an object.');
        }
        $validator->loader()->loadObjectSchema($definition);
        self::walk($validator, $definition, $data, '$', is_string($definition->{'$id'} ?? null) ? $definition->{'$id'} : 'urn:chatom:test:producer');
    }

    private static function validator(): Validator
    {
        /** @var array<string, list<stdClass>> $parsedByKey */
        static $parsedByKey = [];

        $directories = ContractFiles::directories();
        $key = implode("\0", $directories);

        if (! isset($parsedByKey[$key])) {
            $schemas = [];
            foreach ($directories as $directory) {
                foreach (['events', 'json-schema'] as $group) {
                    if (! is_dir($directory.'/'.$group)) {
                        continue;
                    }
                    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory.'/'.$group, FilesystemIterator::SKIP_DOTS));
                    foreach ($iterator as $file) {
                        if ($file instanceof SplFileInfo && $file->getExtension() === 'json') {
                            $schema = json_decode((string) file_get_contents($file->getPathname()), false, flags: JSON_THROW_ON_ERROR);
                            if ($schema instanceof stdClass && isset($schema->{'$id'})) {
                                $schemas[] = $schema;
                            }
                        }
                    }
                }
            }
            $parsedByKey[$key] = $schemas;
        }

        $validator = new Validator;
        $resolver = $validator->loader()->resolver() ?? throw new RuntimeException('Schema resolver is missing.');
        foreach ($parsedByKey[$key] as $schema) {
            $resolver->registerRaw($schema);
        }

        return $validator;
    }

    private static function walk(Validator $validator, mixed $schema, mixed $data, string $path, string $base): void
    {
        if (! $schema instanceof stdClass) {
            return;
        }

        $id = $schema->{'$id'} ?? null;

        if ($id !== null) {
            if (! is_string($id)) {
                throw new RuntimeException('Schema id must be a string.');
            }
            $base = (string) (Uri::merge($id, $base, true) ?? throw new RuntimeException('Invalid schema id.'));
        }

        if (isset($schema->{'$ref'})) {
            $reference = $schema->{'$ref'};

            if (! is_string($reference)) {
                throw new RuntimeException('Schema reference must be a string.');
            }
            $uri = Uri::merge($reference, $base, true) ?? throw new RuntimeException('Invalid schema reference.');
            $resolved = $validator->loader()->loadSchemaById($uri);

            if (! $resolved instanceof Schema) {
                throw new RuntimeException('Unresolved producer schema: '.$reference);
            }
            self::walk($validator, $resolved->info()->data(), $data, $path, (string) $uri);
        }
        $all = $schema->allOf ?? [];

        if (! is_array($all)) {
            throw new RuntimeException('Schema allOf must be an array.');
        }
        foreach ($all as $branch) {
            self::walk($validator, $branch, $data, $path, $base);
        }
        foreach (['anyOf', 'oneOf'] as $union) {
            $branches = $schema->{$union} ?? [];

            if (! is_array($branches)) {
                throw new RuntimeException('Schema union must be an array.');
            }
            foreach ($branches as $branch) {
                if (! is_bool($branch) && ! is_object($branch) && ! is_string($branch)) {
                    throw new RuntimeException('Invalid schema branch.');
                }

                if ($validator->validate($data, $branch)->isValid()) {
                    self::walk($validator, $branch, $data, $path, $base);

                    break;
                }
            }
        }

        $properties = $schema->properties ?? null;

        if ($data instanceof stdClass && $properties !== null) {
            if (! $properties instanceof stdClass) {
                throw new RuntimeException('Schema properties must be an object.');
            }
            foreach (get_object_vars($data) as $key => $value) {
                if (! property_exists($properties, $key)) {
                    throw new RuntimeException('Undeclared producer field '.$path.'.'.$key);
                }
                self::walk($validator, $properties->{$key}, $value, $path.'.'.$key, $base);
            }
        }

        if (is_array($data) && isset($schema->items)) {
            foreach ($data as $index => $value) {
                self::walk($validator, $schema->items, $value, $path.'['.$index.']', $base);
            }
        }
    }
}
