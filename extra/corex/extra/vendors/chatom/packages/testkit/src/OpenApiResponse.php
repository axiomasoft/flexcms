<?php

declare(strict_types=1);

namespace Chatom\Testkit;

use Chatom\Testkit\Internal\Contracts\ContractFiles;
use Illuminate\Testing\TestResponse;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use RuntimeException;
use stdClass;
use Symfony\Component\HttpFoundation\Response;

/** Validates actual HTTP responses and records successful operation coverage. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final class OpenApiResponse
{
    /** @var array<string, array{operation: stdClass, document: stdClass}>|null */
    private static ?array $operations = null;

    /** @var array<string, true> */
    private static array $covered = [];

    /** Select a generated aggregate; by default use installed package documents. */
    public static function useDocument(string $path): void
    {
        self::$operations = [];
        self::loadedKey('custom');
        self::addDocument($path);
        self::resetCoverage();
    }

    public static function resetCoverage(): void
    {
        self::$covered = [];
    }

    /** @return list<string> */
    public static function operationIds(): array
    {
        self::load();

        return array_keys(self::$operations ?? []);
    }

    /** @param TestResponse<Response> $response */
    public static function assert(TestResponse $response, string $operationId): void
    {
        self::load();
        $entry = self::$operations[$operationId] ?? throw new RuntimeException('Undocumented operation: '.$operationId);
        $status = $response->baseResponse->getStatusCode();
        $responses = $entry['operation']->responses ?? null;

        if (! $responses instanceof stdClass) {
            throw new RuntimeException('Invalid OpenAPI responses: '.$operationId);
        }
        $definition = $responses->{(string) $status} ?? throw new RuntimeException("{$operationId}: undocumented status {$status}");

        if (! $definition instanceof stdClass) {
            throw new RuntimeException('Invalid response definition: '.$operationId);
        }
        $definition = self::resolve($definition, $entry['document']);
        $label = $operationId.' '.$status;

        if (! isset($definition->content)) {
            if (! in_array($status, [204, 304], true) || $response->baseResponse->getContent() !== '') {
                throw new RuntimeException($label.': missing response schema or unexpected body');
            }
        } else {
            $mediaType = strtolower(trim(explode(';', (string) $response->headers->get('Content-Type'), 2)[0]));
            $content = $definition->content;

            if (! $content instanceof stdClass || ! ($content->{$mediaType} ?? null) instanceof stdClass) {
                throw new RuntimeException($label.': undocumented content type '.$mediaType);
            }
            $media = $content->{$mediaType};
            $schema = $media->schema ?? throw new RuntimeException($label.': undocumented content type '.$mediaType);
            $payload = json_decode((string) $response->baseResponse->getContent(), false, flags: JSON_THROW_ON_ERROR);

            if ($mediaType === 'application/problem+json' && (! $payload instanceof stdClass || ($payload->status ?? null) !== $status)) {
                throw new RuntimeException($label.': problem status differs from HTTP status');
            }
            ContractSchema::assertDefinition($schema, $payload, $label, $entry['document']);
        }

        if ($status >= 200 && $status < 300) {
            self::$covered[$operationId] = true;
        }
    }

    /** @param list<string>|null $required */
    public static function assertCoverage(?array $required = null): void
    {
        $missing = array_diff($required ?? self::operationIds(), array_keys(self::$covered));

        if ($missing !== []) {
            throw new RuntimeException('Uncovered successful operations: '.implode(', ', $missing));
        }
    }

    private static function load(): void
    {
        if (self::loadedKey() === 'custom' && self::$operations !== null) {
            return;
        }

        $directories = ContractFiles::directories();
        $key = implode("\0", $directories);

        if (self::$operations !== null && self::loadedKey() === $key) {
            return;
        }

        self::$operations = [];
        self::loadedKey($key);
        foreach ($directories as $directory) {
            if (is_file($directory.'/openapi.json')) {
                self::addDocument($directory.'/openapi.json');
            }
        }
    }

    private static function loadedKey(?string $set = null): ?string
    {
        static $key = null;

        if ($set !== null) {
            $key = $set;
        }

        return $key;
    }

    private static function addDocument(string $path): void
    {
        $document = json_decode((string) file_get_contents($path), false, flags: JSON_THROW_ON_ERROR);

        if (! $document instanceof stdClass || ! ($document->paths ?? null) instanceof stdClass) {
            throw new RuntimeException('Invalid OpenAPI document.');
        }
        foreach (get_object_vars($document->paths) as $methods) {
            if (! $methods instanceof stdClass) {
                throw new RuntimeException('Invalid OpenAPI path.');
            }
            foreach (get_object_vars($methods) as $operation) {
                if ($operation instanceof stdClass && isset($operation->operationId)) {
                    $id = $operation->operationId;

                    if (! is_string($id)) {
                        throw new RuntimeException('Invalid operationId.');
                    }

                    if (isset(self::$operations[$id])) {
                        throw new RuntimeException('Duplicate operationId: '.$id);
                    }
                    self::$operations[$id] = ['operation' => $operation, 'document' => $document];
                }
            }
        }
    }

    private static function resolve(stdClass $value, stdClass $document): stdClass
    {
        $visited = [];
        while (isset($value->{'$ref'})) {
            $reference = $value->{'$ref'};

            if (! is_string($reference)) {
                throw new RuntimeException('Invalid response reference.');
            }

            if (! str_starts_with($reference, '#/')) {
                break;
            }

            if (isset($visited[$reference])) {
                throw new RuntimeException('Circular response reference: '.$reference);
            }
            $visited[$reference] = true;
            $value = $document;
            foreach (explode('/', substr($reference, 2)) as $part) {
                $key = str_replace(['~1', '~0'], ['/', '~'], $part);
                $next = $value->{$key} ?? null;

                if (! $next instanceof stdClass) {
                    throw new RuntimeException('Unresolved response reference: '.$reference);
                }
                $value = $next;
            }
        }

        return $value;
    }
}
