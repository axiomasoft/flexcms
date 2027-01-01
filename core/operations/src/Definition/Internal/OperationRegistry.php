<?php

declare(strict_types=1);

namespace Flex\Operations\Definition\Internal;

use Flex\Foundation\Data\Laravel\JsonDocuments;
use Flex\Foundation\Invocation\Contracts\OperationHandler;
use Flex\Foundation\Modules\Compiler\CompiledRegistryStore;
use Flex\Foundation\Modules\Discovery\ModuleDiscoverer;
use Flex\Operations\Definition\Data\Operation;
use Flex\Operations\Definition\Enums\OperationMode;
use Flex\Operations\Definition\Laravel\OperationFactory;
use Flex\Operations\Errors\Enums\OperationsErrorCode;
use Flex\Operations\Errors\Exceptions\ApiError;
use Flex\Operations\Idempotency\Enums\IdempotencyRequirement;
use Flex\Operations\Invocation\Enums\InputEnvelope;
use LogicException;
use Packman\Attributes\Internal;
use Packman\Modules\Contracts\Registry\ModuleRegistry;

#[Internal]
final readonly class OperationRegistry implements \Flex\Operations\Definition\Contracts\OperationRegistry
{
    public function __construct(
        private ModuleRegistry $modules,
        private ?CompiledRegistryStore $compiledModules = null,
        private ?ModuleDiscoverer $discoverer = null,
    ) {}

    /** @return list<Operation> Installed code catalogue; activation and authorization are checked on every dispatch. */
    public function all(string $version): array
    {
        if ($version !== 'v2') {
            return [];
        }

        $operations = [];
        $keys = [];

        $registryFingerprint = CanonicalRegistryFingerprint::of($this->modules->compiled());

        foreach ($this->modules->compiled()->api as $api) {
            if ($api->mode !== 'operation' || $api->version !== $version) {
                continue;
            }

            $operation = OperationFactory::fromDeclaration(api: $api, registryFingerprint: $registryFingerprint);
            $key = $operation->method.':'.preg_replace('/\{[a-zA-Z_][a-zA-Z0-9_]*\}/', '{}', $operation->path);

            if (isset($keys[$key]) || isset($keys['id:'.$operation->id])) {
                throw new LogicException('Duplicate compiled API operation.');
            }

            $keys[$key] = true;
            $keys['id:'.$operation->id] = true;
            $operations[] = $operation;
        }

        $descriptors = match (true) {
            $this->compiledModules !== null && $this->compiledModules->exists() => $this->compiledModules->load()->modules,
            $this->discoverer !== null => $this->discoverer->discover(),
            default => [],
        };

        foreach ($descriptors as $descriptor) {
            $rawOps = $descriptor->rawMetadata['operations'] ?? null;
            if (! is_array($rawOps)) {
                continue;
            }
            foreach ($rawOps as $raw) {
                if (! is_array($raw)) {
                    continue;
                }
                $opVersion = is_string($raw['version'] ?? null) ? $raw['version'] : 'v2';
                if ($opVersion !== $version) {
                    continue;
                }
                $id = is_string($raw['id'] ?? null) ? $raw['id'] : '';
                $method = is_string($raw['method'] ?? null) ? strtoupper($raw['method']) : '';
                $path = is_string($raw['path'] ?? null) ? $raw['path'] : '';
                $ability = is_string($raw['ability'] ?? null) ? $raw['ability'] : '';
                $handler = is_string($raw['handler'] ?? null) ? $raw['handler'] : '';
                if ($id === '' || $method === '' || $path === '' || $ability === '' || ! is_a($handler, OperationHandler::class, true)) {
                    continue;
                }

                $key = $method.':'.preg_replace('/\{[a-zA-Z_][a-zA-Z0-9_]*\}/', '{}', $path);
                if (isset($keys[$key]) || isset($keys['id:'.$id])) {
                    continue;
                }

                $module = is_string($raw['module'] ?? null) && $raw['module'] !== '' ? $raw['module'] : $descriptor->name;
                $mode = OperationMode::tryFrom(is_string($raw['mode'] ?? null) ? $raw['mode'] : 'query') ?? OperationMode::Query;
                $idempotency = IdempotencyRequirement::tryFrom(is_string($raw['idempotency'] ?? null) ? $raw['idempotency'] : 'forbidden') ?? IdempotencyRequirement::Forbidden;
                $successStatus = is_int($raw['successStatus'] ?? null) ? $raw['successStatus'] : 200;
                $inputSchema = is_array($raw['inputSchema'] ?? null) ? $raw['inputSchema'] : ['type' => 'object', 'properties' => [], 'additionalProperties' => false];
                $outputSchema = is_array($raw['outputSchema'] ?? null) ? $raw['outputSchema'] : ['type' => 'object'];
                /** @var array<string, list<string>> $inputRules */
                $inputRules = is_array($raw['inputRules'] ?? null) && $raw['inputRules'] !== []
                    ? $raw['inputRules']
                    : self::deriveInputRules($inputSchema);
                /** @var list<string> $requiredScopes */
                $requiredScopes = is_array($raw['requiredScopes'] ?? null) ? array_values(array_filter($raw['requiredScopes'], 'is_string')) : [];
                /** @var list<string>|null $readFields */
                $readFields = is_array($raw['readFields'] ?? null) ? array_values(array_filter($raw['readFields'], 'is_string')) : null;
                /** @var list<string>|null $writeFields */
                $writeFields = is_array($raw['writeFields'] ?? null) ? array_values(array_filter($raw['writeFields'], 'is_string')) : null;
                $effectMode = is_string($raw['effectMode'] ?? null) ? $raw['effectMode'] : null;

                $contractHash = hash('sha256', json_encode([
                    'module' => $module,
                    'id' => $id,
                    'version' => $opVersion,
                    'method' => $method,
                    'path' => $path,
                    'ability' => $ability,
                    'mode' => $mode->value,
                    'inputSchema' => $inputSchema,
                    'outputSchema' => $outputSchema,
                ], JSON_THROW_ON_ERROR));

                $keys[$key] = true;
                $keys['id:'.$id] = true;
                $operations[] = new Operation(
                    module: $module,
                    id: $id,
                    version: $opVersion,
                    method: $method,
                    path: $path,
                    ability: $ability,
                    handler: $handler,
                    requestSchema: JsonDocuments::capture($inputSchema),
                    responseSchema: JsonDocuments::capture($outputSchema),
                    inputRules: $inputRules,
                    successStatus: $successStatus,
                    mode: $mode,
                    requiredScopes: $requiredScopes,
                    idempotency: $idempotency,
                    readFields: $readFields,
                    writeFields: $writeFields,
                    contractHash: $contractHash,
                    effectMode: $effectMode,
                    executionSupported: true,
                    inputEnvelope: InputEnvelope::forMethod($method),
                    mcp: (bool) ($raw['mcp'] ?? false),
                    mcpCategory: is_string($raw['mcpCategory'] ?? null) ? $raw['mcpCategory'] : 'read',
                    description: is_string($raw['description'] ?? null) ? $raw['description'] : '',
                    readOnlyHint: array_key_exists('readOnlyHint', $raw) ? (bool) $raw['readOnlyHint'] : true,
                    destructiveHint: (bool) ($raw['destructiveHint'] ?? false),
                    idempotentHint: array_key_exists('idempotentHint', $raw) ? (bool) $raw['idempotentHint'] : true,
                    openWorldHint: (bool) ($raw['openWorldHint'] ?? false),
                    requiresElicitation: (bool) ($raw['requiresElicitation'] ?? false),
                );
            }
        }

        // Literal routes precede parameter routes; the remaining order is deterministic.
        usort($operations, static function (Operation $a, Operation $b): int {
            $parameters = substr_count($a->path, '{') <=> substr_count($b->path, '{');
            $path = strcmp($a->path, $b->path);

            return $parameters !== 0 ? $parameters : ($path !== 0 ? $path : strcmp($a->method, $b->method));
        });

        return $operations;
    }

    /** @return array{Operation, array<string, string>} */
    public function match(string $version, string $method, string $path): array
    {
        foreach ($this->all($version) as $operation) {
            if ($operation->method !== $method) {
                continue;
            }

            $names = [];
            $segments = [];

            foreach (explode('/', $operation->path) as $segment) {
                if (preg_match('/^\{([a-zA-Z_][a-zA-Z0-9_]*)\}$/D', $segment, $parameter) === 1) {
                    $names[] = $parameter[1];
                    $segments[] = '([^/]+)';
                } else {
                    $segments[] = preg_quote($segment, '#');
                }
            }

            if (preg_match('#^'.implode('/', $segments).'$#D', $path, $matches) === 1) {
                array_shift($matches);

                return [$operation, array_combine($names, $matches)];
            }
        }

        throw new ApiError(errorCode: OperationsErrorCode::OperationNotFound, status: 404, message: 'Operation not found.');
    }

    public function find(string $version, string $operationId): ?Operation
    {
        foreach ($this->all($version) as $operation) {
            if ($operation->id === $operationId) {
                return $operation;
            }
        }

        return null;
    }

    /**
     * Derives strict Laravel validation rules from a JSON Schema object when an operation
     * declares `inputSchema` without explicit `inputRules`.
     *
     * @param  array<array-key, mixed>  $schema
     * @return array<string, list<string>>
     */
    private static function deriveInputRules(array $schema): array
    {
        $properties = $schema['properties'] ?? null;
        if (! is_array($properties) || $properties === []) {
            return [];
        }

        $requiredList = is_array($schema['required'] ?? null)
            ? array_values(array_filter($schema['required'], 'is_string'))
            : [];

        $rules = [];
        foreach ($properties as $name => $definition) {
            if (! is_string($name) || ! is_array($definition)) {
                continue;
            }

            $fieldRules = [in_array($name, $requiredList, true) ? 'required' : 'sometimes'];
            $rawType = $definition['type'] ?? null;
            $types = is_array($rawType)
                ? array_values(array_filter($rawType, 'is_string'))
                : (is_string($rawType) ? [$rawType] : []);

            if (in_array('null', $types, true)) {
                $fieldRules[] = 'nullable';
            }

            $nonNull = array_values(array_filter($types, static fn (string $t): bool => $t !== 'null'));
            if (count($nonNull) === 1) {
                $mapped = match ($nonNull[0]) {
                    'string' => 'string',
                    'integer' => 'integer',
                    'number' => 'numeric',
                    'boolean' => 'boolean',
                    'array', 'object' => 'array',
                    default => null,
                };
                if ($mapped !== null) {
                    $fieldRules[] = $mapped;
                }
            }

            $rules[$name] = $fieldRules;
        }

        return $rules;
    }
}
