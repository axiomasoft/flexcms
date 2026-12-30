<?php

declare(strict_types=1);

namespace FlexCMS\Runtime\Operations;

use FlexCMS\Kernel\Json\JcsCanonicalizer;
use FlexCMS\Kernel\Json\JcsDigest;
use InvalidArgumentException;
use Opis\JsonSchema\Validator;
use RuntimeException;
use stdClass;

/**
 * Deterministic AOT compiler producing OPcache static PHP arrays and OpenAPI/Wire/AsyncAPI/MCP
 * contract artifacts signed with RFC 8785 JCS SHA-256 digests (ADR-N02, ADR-N17, S02, S11, S17).
 *
 * Strictly zero wall-clock timestamps, zero random values, and zero product literals.
 */
final readonly class ManifestCompiler
{
    private const int JSON_PRETTY_FLAGS = JSON_PRETTY_PRINT
        | JSON_UNESCAPED_SLASHES
        | JSON_UNESCAPED_UNICODE
        | JSON_THROW_ON_ERROR;

    private const string MCP_NAME_PATTERN = '/^(?!mcp__)[a-z][a-z0-9_]{2,63}$/D';

    private const array SCHEMA_MAP_KEYS = [
        'properties',
        'patternProperties',
        '$defs',
        'definitions',
        'dependentSchemas',
    ];

    public function __construct(
        private JcsCanonicalizer $canonicalizer = new JcsCanonicalizer,
        private RecursiveBoundarySchemaValidator $boundaryValidator = new RecursiveBoundarySchemaValidator,
    ) {}

    /**
     * @param  list<CompiledModuleSpec>  $modules
     */
    #[\NoDiscard]
    public function compile(array $modules, ManifestCompilerConfig $config): ManifestCompilationResult
    {
        foreach ($modules as $module) {
            if ($module->cellId !== $config->cellId) {
                throw new InvalidArgumentException(sprintf(
                    'Module "%s" belongs to cell "%s", cannot compile into cell "%s".',
                    $module->moduleSlug,
                    $module->cellId,
                    $config->cellId,
                ));
            }
        }

        $sortedModules = $modules;
        usort(
            $sortedModules,
            static fn (CompiledModuleSpec $a, CompiledModuleSpec $b): int => strcmp($a->moduleSlug, $b->moduleSlug),
        );

        /** @var array<string, string> $seenModules */
        $seenModules = [];
        /** @var array<string, string> $seenSchemas */
        $seenSchemas = [];
        /** @var array<string, string> $seenPermissions */
        $seenPermissions = [];
        /** @var array<string, string> $seenOperations */
        $seenOperations = [];
        /** @var array<string, string> $seenRestRoutes */
        $seenRestRoutes = [];
        /** @var array<string, string> $seenWireRoutes */
        $seenWireRoutes = [];
        /** @var array<string, string> $seenMcpTools */
        $seenMcpTools = [];
        /** @var array<string, string> $seenConsumers */
        $seenConsumers = [];
        /** @var array<string, string> $seenPlacements */
        $seenPlacements = [];

        /** @var array<string, array<string, mixed>> $normalizedModules */
        $normalizedModules = [];
        /** @var array<string, array<string, mixed>> $operationsById */
        $operationsById = [];
        /** @var array<string, array<string, mixed>> $restRoutes */
        $restRoutes = [];
        /** @var array<string, array<string, mixed>> $wireRoutes */
        $wireRoutes = [];
        /** @var array<string, array<string, mixed>> $mcpRoutes */
        $mcpRoutes = [];
        /** @var list<array<string, mixed>> $allConsumers */
        $allConsumers = [];

        foreach ($sortedModules as $module) {
            if (isset($seenModules[$module->moduleSlug])) {
                throw new InvalidArgumentException(sprintf(
                    'Duplicate moduleSlug "%s" in cell "%s".',
                    $module->moduleSlug,
                    $config->cellId,
                ));
            }
            $seenModules[$module->moduleSlug] = $module->composerPackage;

            $ownedSchemas = $module->ownedSchemas;
            sort($ownedSchemas, SORT_STRING);
            foreach ($ownedSchemas as $schemaName) {
                if (isset($seenSchemas[$schemaName])) {
                    throw new InvalidArgumentException(sprintf(
                        'Schema ownership collision on "%s" between modules "%s" and "%s".',
                        $schemaName,
                        $seenSchemas[$schemaName],
                        $module->moduleSlug,
                    ));
                }
                $seenSchemas[$schemaName] = $module->moduleSlug;
            }

            $modulePermKeys = $module->permissionKeys;
            sort($modulePermKeys, SORT_STRING);
            foreach ($modulePermKeys as $permKey) {
                if (isset($seenPermissions[$permKey])) {
                    throw new InvalidArgumentException(sprintf(
                        'Permission key collision on "%s" between modules "%s" and "%s" (ADR-N17).',
                        $permKey,
                        $seenPermissions[$permKey],
                        $module->moduleSlug,
                    ));
                }
                $seenPermissions[$permKey] = $module->moduleSlug;
            }

            $sortedOps = $module->operations;
            usort(
                $sortedOps,
                static fn (CompiledOperationSpec $a, CompiledOperationSpec $b): int => strcmp($a->operationId, $b->operationId),
            );

            $moduleOperationIds = [];
            foreach ($sortedOps as $op) {
                if (isset($seenOperations[$op->operationId])) {
                    throw new InvalidArgumentException(sprintf(
                        'Operation ID collision on "%s" between modules "%s" and "%s".',
                        $op->operationId,
                        $seenOperations[$op->operationId],
                        $module->moduleSlug,
                    ));
                }
                $seenOperations[$op->operationId] = $module->moduleSlug;
                $moduleOperationIds[] = $op->operationId;

                if ($op->inputSchema !== []) {
                    $this->boundaryValidator->validate($op->inputSchema, $config->boundaryPolicy, true, '#');
                }
                if ($op->outputSchema !== []) {
                    $this->boundaryValidator->validate($op->outputSchema, $config->boundaryPolicy, false, '#');
                }

                $normalizedOp = $this->normalizeOperation($op, $module->moduleSlug);

                if ($op->rest !== null) {
                    $restMethod = strtoupper(self::stringField($op->rest, 'method'));
                    $restPath = self::stringField($op->rest, 'path');
                    $restKey = $restMethod.' '.$restPath;
                    if (isset($seenRestRoutes[$restKey])) {
                        throw new InvalidArgumentException(sprintf(
                            'REST route collision on "%s" between operations "%s" and "%s".',
                            $restKey,
                            $seenRestRoutes[$restKey],
                            $op->operationId,
                        ));
                    }
                    $seenRestRoutes[$restKey] = $op->operationId;
                    $restRoutes[$restKey] = [
                        'operation_id' => $op->operationId,
                        'method' => $restMethod,
                        'path' => $restPath,
                    ];
                }

                if ($op->wire !== null) {
                    $wireMethod = strtoupper(self::stringField($op->wire, 'method', 'POST'));
                    $wirePath = self::stringField($op->wire, 'path');
                    $wireKey = $wireMethod.' '.$wirePath;
                    if (isset($seenWireRoutes[$wireKey])) {
                        throw new InvalidArgumentException(sprintf(
                            'Wire route collision on "%s" between operations "%s" and "%s".',
                            $wireKey,
                            $seenWireRoutes[$wireKey],
                            $op->operationId,
                        ));
                    }
                    $seenWireRoutes[$wireKey] = $op->operationId;
                    $wireRoutes[$wireKey] = [
                        'operation_id' => $op->operationId,
                        'method' => $wireMethod,
                        'path' => $wirePath,
                    ];
                }

                if ($op->mcp !== null) {
                    $mcpName = self::stringField($op->mcp, 'name');
                    if (preg_match(self::MCP_NAME_PATTERN, $mcpName) !== 1) {
                        throw new InvalidArgumentException(sprintf(
                            'MCP tool name "%s" on operation "%s" must match ^(?!mcp__)[a-z][a-z0-9_]{2,63}$ without dots.',
                            $mcpName,
                            $op->operationId,
                        ));
                    }
                    if (isset($seenMcpTools[$mcpName])) {
                        throw new InvalidArgumentException(sprintf(
                            'MCP tool name collision on "%s" between operations "%s" and "%s".',
                            $mcpName,
                            $seenMcpTools[$mcpName],
                            $op->operationId,
                        ));
                    }
                    $seenMcpTools[$mcpName] = $op->operationId;
                    $mcpRoutes[$mcpName] = [
                        'operation_id' => $op->operationId,
                        'name' => $mcpName,
                    ];
                }

                $operationsById[$op->operationId] = $normalizedOp;
            }

            $normalizedConsumers = $this->normalizeMapList($module->eventConsumers);
            foreach ($normalizedConsumers as $consumer) {
                $consumerName = self::stringField($consumer, 'consumerName', self::stringField($consumer, 'consumer_name'));
                if ($consumerName !== '') {
                    if (isset($seenConsumers[$consumerName])) {
                        throw new InvalidArgumentException(sprintf(
                            'Event consumer collision on "%s" between modules "%s" and "%s".',
                            $consumerName,
                            $seenConsumers[$consumerName],
                            $module->moduleSlug,
                        ));
                    }
                    $seenConsumers[$consumerName] = $module->moduleSlug;
                }
                $allConsumers[] = [
                    'module_slug' => $module->moduleSlug,
                    ...$consumer,
                ];
            }

            $normalizedPlacements = $this->normalizeMapList($module->placements);
            foreach ($normalizedPlacements as $placement) {
                $placementId = self::stringField($placement, 'placementId', self::stringField($placement, 'placement_id'));
                if ($placementId !== '') {
                    if (isset($seenPlacements[$placementId])) {
                        throw new InvalidArgumentException(sprintf(
                            'Placement ID collision on "%s" between modules "%s" and "%s".',
                            $placementId,
                            $seenPlacements[$placementId],
                            $module->moduleSlug,
                        ));
                    }
                    $seenPlacements[$placementId] = $module->moduleSlug;
                }
            }

            $normalizedModules[$module->moduleSlug] = [
                'module_slug' => $module->moduleSlug,
                'cell_id' => $module->cellId,
                'composer_package' => $module->composerPackage,
                'owned_schemas' => $ownedSchemas,
                'operation_ids' => $moduleOperationIds,
                'permission_keys' => $modulePermKeys,
                'event_consumers' => $normalizedConsumers,
                'placements' => $normalizedPlacements,
            ];
        }

        ksort($normalizedModules, SORT_STRING);
        ksort($operationsById, SORT_STRING);
        ksort($restRoutes, SORT_STRING);
        ksort($wireRoutes, SORT_STRING);
        ksort($mcpRoutes, SORT_STRING);

        $allPermissionKeys = array_keys($seenPermissions);
        sort($allPermissionKeys, SORT_STRING);

        $manifestCore = [
            'schema_version' => 1,
            'cell' => $config->cellId,
            'header_prefix' => $config->headerPrefix,
            'mcp_protocol_version' => $config->mcpProtocolVersion,
            'modules' => $normalizedModules,
            'operations' => $operationsById,
            'routes' => [
                'rest' => $restRoutes,
                'wire' => $wireRoutes,
                'mcp' => $mcpRoutes,
            ],
            'permissions' => $allPermissionKeys,
        ];

        $canonicalManifest = $this->canonicalizer->canonicalizeValue(
            $this->prepareForJsonEncoding($manifestCore),
        );
        $manifestJcsHash = JcsDigest::ofCanonical($canonicalManifest)->value;

        $phpManifestArray = [
            'schema_version' => 1,
            'cell' => $config->cellId,
            'manifest_hash' => $manifestJcsHash,
            'header_prefix' => $config->headerPrefix,
            'mcp_protocol_version' => $config->mcpProtocolVersion,
            'modules' => $normalizedModules,
            'operations' => $operationsById,
            'routes' => [
                'rest' => $restRoutes,
                'wire' => $wireRoutes,
                'mcp' => $mcpRoutes,
            ],
            'permissions' => $allPermissionKeys,
        ];

        $phpCacheContent = "<?php\n\ndeclare(strict_types=1);\n\nreturn ".$this->exportPhpValue($phpManifestArray, 0).";\n";
        $openApiYaml = $this->buildOpenApiYaml($operationsById, $config, $manifestJcsHash);
        $wireJson = $this->buildWireJson($operationsById, $config, $manifestJcsHash);
        $asyncApiYaml = $this->buildAsyncApiYaml($allConsumers, $config, $manifestJcsHash);
        $mcpToolsJson = $this->buildMcpToolsJson($operationsById, $config, $manifestJcsHash);

        return new ManifestCompilationResult(
            cellId: $config->cellId,
            manifestJcsHash: $manifestJcsHash,
            phpCacheContent: $phpCacheContent,
            openApiYaml: $openApiYaml,
            wireJson: $wireJson,
            asyncApiYaml: $asyncApiYaml,
            mcpToolsJson: $mcpToolsJson,
            operationsCount: count($operationsById),
            mcpToolsCount: count($mcpRoutes),
        );
    }

    #[\NoDiscard]
    public function writeArtifacts(
        ManifestCompilationResult $result,
        ManifestCompilerConfig $config,
        bool $checkOnly = false,
    ): bool {
        $contractsDir = rtrim($config->contractsOutputDir, '/');
        $targets = [$config->phpCachePath => $result->phpCacheContent];
        foreach ($result->contractFiles() as $fileName => $bytes) {
            $targets[$contractsDir.'/'.$fileName] = $bytes;
        }

        if ($checkOnly) {
            foreach ($targets as $filePath => $expectedBytes) {
                if (! is_file($filePath)) {
                    return false;
                }

                $actualBytes = file_get_contents($filePath);
                if (! is_string($actualBytes) || ! hash_equals($expectedBytes, $actualBytes)) {
                    return false;
                }
            }

            return true;
        }

        foreach ($targets as $filePath => $expectedBytes) {
            $dir = dirname($filePath);
            if (! is_dir($dir) && ! mkdir($dir, 0755, true) && ! is_dir($dir)) {
                throw new RuntimeException(sprintf('Unable to create directory "%s".', $dir));
            }

            if (file_put_contents($filePath, $expectedBytes) === false) {
                throw new RuntimeException(sprintf('Unable to write compiled manifest artifact "%s".', $filePath));
            }
        }

        return true;
    }

    /**
     * Validates a single unified v2 app/vertical manifest against the JSON Schema Draft 2020-12
     * contract and semantic cross-field invariants (S02, ADR-N21, ADR-N24).
     *
     * @param  array<string, mixed>|string  $rawManifest  Raw JSON string or decoded associative array
     * @return array<string, mixed> Canonicalized associative manifest array
     */
    #[\NoDiscard]
    public function validateAppManifestV2(array|string $rawManifest, ?string $schemaJson = null): array
    {
        if (is_string($rawManifest)) {
            $canonicalRaw = $this->canonicalizer->canonicalize($rawManifest, true);
            $decodedObj = json_decode($canonicalRaw, false, 512, JSON_THROW_ON_ERROR);
            /** @var mixed $decodedAssoc */
            $decodedAssoc = json_decode($canonicalRaw, true, 512, JSON_THROW_ON_ERROR);
        } else {
            $canonicalRaw = $this->canonicalizer->canonicalizeValue(
                $this->prepareAppManifestForJson($rawManifest),
                true,
            );
            $decodedObj = json_decode($canonicalRaw, false, 512, JSON_THROW_ON_ERROR);
            /** @var mixed $decodedAssoc */
            $decodedAssoc = json_decode($canonicalRaw, true, 512, JSON_THROW_ON_ERROR);
        }

        if (! $decodedObj instanceof stdClass || ! is_array($decodedAssoc)) {
            throw new InvalidArgumentException('App manifest v2 must decode to a JSON object.');
        }

        $resolvedSchemaJson = $schemaJson ?? $this->resolveDefaultAppManifestV2SchemaJson();
        /** @var mixed $schemaNode */
        $schemaNode = json_decode($resolvedSchemaJson, true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($schemaNode)) {
            throw new InvalidArgumentException('App manifest v2 schema JSON must decode to an object.');
        }

        $this->assertDraft202012Node($decodedObj, $schemaNode, '$');

        if (class_exists(Validator::class)) {
            $result = (new Validator)->validate($decodedObj, $resolvedSchemaJson);
            if (! $result->isValid()) {
                $detail = $result->error()?->message() ?? 'schema mismatch';
                throw new InvalidArgumentException(sprintf('App manifest v2 failed JSON Schema validation: %s', $detail));
            }
        }

        $this->assertAppManifestV2Semantics($decodedAssoc);

        return $decodedAssoc;
    }

    /**
     * Validates a set of v2 app/vertical manifests, verifies zero cross-manifest identifier collisions,
     * and optionally writes the OPcache-friendly static array to `$outputCachePath` (e.g. `bootstrap/cache/verticals.php`).
     *
     * @param  list<array<string, mixed>|string>  $manifests
     * @return array{
     *   schema_version: string,
     *   registry_jcs_sha256: string,
     *   apps: array<string, array<string, mixed>>
     * }
     */
    #[\NoDiscard]
    public function compileVerticalManifests(
        array $manifests,
        ?string $outputCachePath = null,
        ?string $schemaJson = null,
    ): array {
        $resolvedSchema = $schemaJson ?? $this->resolveDefaultAppManifestV2SchemaJson();

        /** @var array<string, string> $seenAppCodes */
        $seenAppCodes = [];
        /** @var array<string, string> $seenSlugs */
        $seenSlugs = [];
        /** @var array<string, string> $seenSchemas */
        $seenSchemas = [];
        /** @var array<string, string> $seenTypeKeys */
        $seenTypeKeys = [];
        /** @var array<string, string> $seenPermissions */
        $seenPermissions = [];
        /** @var array<string, string> $seenPlacements */
        $seenPlacements = [];
        /** @var array<string, string> $seenMcpTools */
        $seenMcpTools = [];

        /** @var array<string, array<string, mixed>> $compiledApps */
        $compiledApps = [];

        foreach ($manifests as $raw) {
            $manifest = $this->validateAppManifestV2($raw, $resolvedSchema);
            $appCode = self::stringField($manifest, 'app_code');
            $slug = self::stringField($manifest, 'slug');

            if (isset($seenAppCodes[$appCode])) {
                throw new InvalidArgumentException(sprintf(
                    'App manifest collision on app_code "%s" between "%s" and "%s".',
                    $appCode,
                    $seenAppCodes[$appCode],
                    $slug,
                ));
            }
            $seenAppCodes[$appCode] = $slug;

            if (isset($seenSlugs[$slug])) {
                throw new InvalidArgumentException(sprintf(
                    'App manifest collision on slug "%s" between "%s" and "%s".',
                    $slug,
                    $seenSlugs[$slug],
                    $appCode,
                ));
            }
            $seenSlugs[$slug] = $appCode;

            $dbBlock = $manifest['database'] ?? null;
            if (is_array($dbBlock)) {
                $dbSchema = self::stringField($dbBlock, 'schema_name');
                if ($dbSchema !== '') {
                    if (isset($seenSchemas[$dbSchema])) {
                        throw new InvalidArgumentException(sprintf(
                            'Database schema collision on "%s" between "%s" and "%s".',
                            $dbSchema,
                            $seenSchemas[$dbSchema],
                            $slug,
                        ));
                    }
                    $seenSchemas[$dbSchema] = $slug;
                }
            }

            foreach (($manifest['entity_types'] ?? []) as $entitySpec) {
                if (! is_array($entitySpec)) {
                    continue;
                }
                $typeKey = self::stringField($entitySpec, 'type_key');
                if (isset($seenTypeKeys[$typeKey])) {
                    throw new InvalidArgumentException(sprintf(
                        'Entity type_key collision on "%s" between "%s" and "%s".',
                        $typeKey,
                        $seenTypeKeys[$typeKey],
                        $slug,
                    ));
                }
                $seenTypeKeys[$typeKey] = $slug;
            }

            $permBlock = $manifest['permissions'] ?? null;
            if (is_array($permBlock) && is_array($permBlock['catalog'] ?? null)) {
                foreach ($permBlock['catalog'] as $permSpec) {
                    if (! is_array($permSpec)) {
                        continue;
                    }
                    $permKey = self::stringField($permSpec, 'key');
                    if (isset($seenPermissions[$permKey])) {
                        throw new InvalidArgumentException(sprintf(
                            'Permission key collision on "%s" between "%s" and "%s".',
                            $permKey,
                            $seenPermissions[$permKey],
                            $slug,
                        ));
                    }
                    $seenPermissions[$permKey] = $slug;
                }
            }

            foreach (($manifest['placements'] ?? []) as $placementSpec) {
                if (! is_array($placementSpec)) {
                    continue;
                }
                $placementCode = self::stringField($placementSpec, 'placement_code');
                if (isset($seenPlacements[$placementCode])) {
                    throw new InvalidArgumentException(sprintf(
                        'Placement code collision on "%s" between "%s" and "%s".',
                        $placementCode,
                        $seenPlacements[$placementCode],
                        $slug,
                    ));
                }
                $seenPlacements[$placementCode] = $slug;
            }

            $opsBlock = $manifest['operations'] ?? null;
            if (is_array($opsBlock) && is_array($opsBlock['mcp_tools'] ?? null)) {
                foreach ($opsBlock['mcp_tools'] as $toolSpec) {
                    if (! is_array($toolSpec)) {
                        continue;
                    }
                    $toolName = self::stringField($toolSpec, 'name');
                    if (isset($seenMcpTools[$toolName])) {
                        throw new InvalidArgumentException(sprintf(
                            'MCP tool collision on "%s" between "%s" and "%s".',
                            $toolName,
                            $seenMcpTools[$toolName],
                            $slug,
                        ));
                    }
                    $seenMcpTools[$toolName] = $slug;
                }
            }

            $extBlock = $manifest['external_runtime'] ?? null;
            if (is_array($extBlock) && is_array($extBlock['external_mcp'] ?? null)) {
                $pinned = $extBlock['external_mcp']['pinned_tools'] ?? [];
                if (is_array($pinned)) {
                    foreach ($pinned as $pinnedSpec) {
                        if (! is_array($pinnedSpec)) {
                            continue;
                        }
                        $pinnedName = self::stringField($pinnedSpec, 'name');
                        if (isset($seenMcpTools[$pinnedName]) && $seenMcpTools[$pinnedName] !== $slug) {
                            throw new InvalidArgumentException(sprintf(
                                'Pinned MCP tool collision on "%s" between "%s" and "%s".',
                                $pinnedName,
                                $seenMcpTools[$pinnedName],
                                $slug,
                            ));
                        }
                        $seenMcpTools[$pinnedName] = $slug;
                    }
                }
            }

            $canonicalManifest = $this->canonicalizer->canonicalizeValue(
                $this->prepareAppManifestForJson($manifest),
                true,
            );
            $manifestDigest = hash('sha256', $canonicalManifest);

            $compiledApps[$slug] = [
                'manifest' => $manifest,
                'manifest_sha256' => $manifestDigest,
                'manifest_jcs_digest' => JcsDigest::ofCanonical($canonicalManifest)->value,
            ];
        }

        ksort($compiledApps, SORT_STRING);

        $registryCore = [
            'schema_version' => '2.0',
            'apps' => $compiledApps,
        ];
        $canonicalRegistry = $this->canonicalizer->canonicalizeValue(
            $this->prepareAppManifestForJson($registryCore),
            true,
        );
        $registryHash = hash('sha256', $canonicalRegistry);

        $compiledPayload = [
            'schema_version' => '2.0',
            'registry_jcs_sha256' => $registryHash,
            'apps' => $compiledApps,
        ];

        if ($outputCachePath !== null) {
            $cacheDir = dirname($outputCachePath);
            if (! is_dir($cacheDir) && ! mkdir($cacheDir, 0755, true) && ! is_dir($cacheDir)) {
                throw new RuntimeException(sprintf('Unable to create vertical cache directory "%s".', $cacheDir));
            }
            $phpCode = "<?php\n\ndeclare(strict_types=1);\n\nreturn ".$this->exportPhpValue($compiledPayload, 0).";\n";
            $temporary = $outputCachePath.'.'.bin2hex(random_bytes(12)).'.tmp';
            try {
                if (file_put_contents($temporary, $phpCode) !== strlen($phpCode) || ! rename($temporary, $outputCachePath)) {
                    throw new RuntimeException(sprintf('Unable to write vertical registry cache "%s".', $outputCachePath));
                }
            } finally {
                if (is_file($temporary)) {
                    unlink($temporary);
                }
            }
            if (function_exists('opcache_invalidate')) {
                opcache_invalidate($outputCachePath, true);
            }
        }

        return $compiledPayload;
    }

    /**
     * @return array<string, mixed>
     */
    private function normalizeOperation(CompiledOperationSpec $op, string $moduleSlug): array
    {
        $rest = null;
        if ($op->rest !== null) {
            $middleware = self::stringListField($op->rest, 'middleware');
            $rest = [
                'method' => strtoupper(self::stringField($op->rest, 'method')),
                'path' => self::stringField($op->rest, 'path'),
                'version' => self::stringField($op->rest, 'version', 'v1'),
                'successStatus' => self::intField($op->rest, 'successStatus', 200),
                'middleware' => $middleware,
            ];
        }

        $wire = null;
        if ($op->wire !== null) {
            $callers = self::stringListField($op->wire, 'allowedCallers');
            sort($callers, SORT_STRING);
            $wire = [
                'method' => strtoupper(self::stringField($op->wire, 'method', 'POST')),
                'path' => self::stringField($op->wire, 'path'),
                'allowedCallers' => $callers,
                'mutation' => self::boolField($op->wire, 'mutation', $op->mutation),
                'minCallerBudgetMs' => self::intField($op->wire, 'minCallerBudgetMs', 201),
                'minReceiverBudgetMs' => self::intField($op->wire, 'minReceiverBudgetMs', 151),
            ];
        }

        $mcp = null;
        if ($op->mcp !== null) {
            $mcp = [
                'name' => self::stringField($op->mcp, 'name'),
                'description' => self::stringField($op->mcp, 'description', $op->summary),
                'readOnlyHint' => self::boolField($op->mcp, 'readOnlyHint', ! $op->mutation),
                'destructiveHint' => self::boolField($op->mcp, 'destructiveHint', false),
                'idempotentHint' => self::boolField($op->mcp, 'idempotentHint', false),
                'openWorldHint' => self::boolField($op->mcp, 'openWorldHint', false),
                'pinnedDiscovery' => self::boolField($op->mcp, 'pinnedDiscovery', false),
            ];
        }

        $entitlements = $this->normalizeMapList($op->entitlements);
        $permissions = $this->normalizeMapList($op->permissions);

        $inputSchema = $this->sortSchemaKeysRecursively($op->inputSchema);
        $outputSchema = $this->sortSchemaKeysRecursively($op->outputSchema);

        $hashSubject = [
            'operation_id' => $op->operationId,
            'mutation' => $op->mutation,
            'idempotency_policy' => $op->idempotencyPolicy,
            'hitl_policy' => $op->hitlPolicy,
            'transactional' => $op->transactional,
            'default_timeout_ms' => $op->defaultTimeoutMs,
            'rest' => $rest,
            'wire' => $wire,
            'mcp' => $mcp,
            'entitlements' => $entitlements,
            'permissions' => $permissions,
            'input_schema' => $this->prepareSchemaForJson($inputSchema),
            'output_schema' => $this->prepareSchemaForJson($outputSchema),
        ];

        $computedHash = JcsDigest::ofCanonical(
            $this->canonicalizer->canonicalizeValue($hashSubject),
        )->value;

        if ($op->contractHash !== '') {
            $suppliedDigest = new JcsDigest($op->contractHash);
            if (! $suppliedDigest->equals(new JcsDigest($computedHash))) {
                throw new InvalidArgumentException(sprintf(
                    'Operation "%s" supplied contractHash "%s" does not match computed contract hash "%s".',
                    $op->operationId,
                    $suppliedDigest->value,
                    $computedHash,
                ));
            }
        }

        $contractHash = $computedHash;

        return [
            'operation_id' => $op->operationId,
            'module_slug' => $moduleSlug,
            'handler_class' => $op->handlerClass,
            'input_class' => $op->inputClass,
            'output_class' => $op->outputClass,
            'mutation' => $op->mutation,
            'idempotency_policy' => $op->idempotencyPolicy,
            'hitl_policy' => $op->hitlPolicy,
            'transactional' => $op->transactional,
            'default_timeout_ms' => $op->defaultTimeoutMs,
            'summary' => $op->summary,
            'rest' => $rest,
            'wire' => $wire,
            'mcp' => $mcp,
            'entitlements' => $entitlements,
            'permissions' => $permissions,
            'input_schema' => $inputSchema,
            'output_schema' => $outputSchema,
            'contract_hash' => $contractHash,
        ];
    }

    /**
     * @param  array<string, array<string, mixed>>  $operationsById
     */
    private function buildOpenApiYaml(
        array $operationsById,
        ManifestCompilerConfig $config,
        string $manifestJcsHash,
    ): string {
        /** @var array<string, array<string, array<string, mixed>>> $paths */
        $paths = [];
        /** @var array<string, array<string, mixed>> $componentSchemas */
        $componentSchemas = [];

        foreach ($operationsById as $opId => $op) {
            $rest = $op['rest'] ?? null;
            if (! is_array($rest)) {
                continue;
            }

            $path = self::stringField($rest, 'path');
            $methodLower = strtolower(self::stringField($rest, 'method', 'POST'));
            $statusKey = (string) self::intField($rest, 'successStatus', 200);

            /** @var array<string, mixed> $inputSchema */
            $inputSchema = is_array($op['input_schema'] ?? null) ? $op['input_schema'] : [];
            /** @var array<string, mixed> $outputSchema */
            $outputSchema = is_array($op['output_schema'] ?? null) ? $op['output_schema'] : [];

            $preparedInput = $inputSchema !== []
                ? $this->hoistSchemaDefsForOpenApi($inputSchema, $componentSchemas)
                : [];
            $preparedOutput = $outputSchema !== []
                ? $this->hoistSchemaDefsForOpenApi($outputSchema, $componentSchemas)
                : [];

            $operationItem = [
                'operationId' => $opId,
                'summary' => self::stringField($op, 'summary'),
                'x-idempotency-policy' => self::stringField($op, 'idempotency_policy'),
                'x-hitl-policy' => self::stringField($op, 'hitl_policy'),
                'x-contract-hash' => self::stringField($op, 'contract_hash'),
            ];

            if (in_array($methodLower, ['get', 'head'], true)) {
                $parameters = $this->buildOpenApiParameters($path, $preparedInput);
                if ($parameters !== []) {
                    $operationItem['parameters'] = $parameters;
                }
            } elseif ($preparedInput !== []) {
                $operationItem['requestBody'] = [
                    'required' => true,
                    'content' => [
                        'application/json' => [
                            'schema' => $preparedInput,
                        ],
                    ],
                ];
            }

            $operationItem['responses'] = [
                $statusKey => [
                    'description' => 'Operation response',
                    'content' => [
                        'application/json' => [
                            'schema' => $preparedOutput !== []
                                ? $preparedOutput
                                : ['type' => 'object'],
                        ],
                    ],
                ],
            ];

            $paths[$path][$methodLower] = $operationItem;
        }

        ksort($paths, SORT_STRING);
        foreach ($paths as $p => $methods) {
            ksort($methods, SORT_STRING);
            $paths[$p] = $methods;
        }

        $doc = [
            'openapi' => '3.1.0',
            'info' => [
                'title' => sprintf('Cell %s HTTP API', $config->cellId),
                'version' => '1.0.0',
                'x-cell' => $config->cellId,
                'x-header-prefix' => $config->headerPrefix,
                'x-manifest-hash' => $manifestJcsHash,
            ],
            'paths' => $paths === [] ? new stdClass : $paths,
        ];

        if ($componentSchemas !== []) {
            ksort($componentSchemas, SORT_STRING);
            $doc['components'] = [
                'schemas' => $componentSchemas,
            ];
        }

        return $this->emitYaml($doc, 0)."\n";
    }

    /**
     * @param  array<string, mixed>  $inputSchema
     * @return list<array<string, mixed>>
     */
    private function buildOpenApiParameters(string $path, array $inputSchema): array
    {
        $pathParams = [];
        if (preg_match_all('/\{([A-Za-z0-9_.-]+)\}/', $path, $matches) > 0) {
            foreach ($matches[1] as $paramName) {
                $pathParams[$paramName] = true;
            }
        }

        $requiredSet = [];
        if (isset($inputSchema['required']) && is_array($inputSchema['required'])) {
            foreach ($inputSchema['required'] as $reqField) {
                if (is_string($reqField) && $reqField !== '') {
                    $requiredSet[$reqField] = true;
                }
            }
        }

        $parameters = [];
        $emittedNames = [];

        $properties = $inputSchema['properties'] ?? null;
        if (is_array($properties)) {
            $propNames = array_map(strval(...), array_keys($properties));
            sort($propNames, SORT_STRING);

            foreach ($propNames as $propName) {
                $propSchema = $properties[$propName];
                $isPathParam = isset($pathParams[$propName]);
                $emittedNames[$propName] = true;

                $parameters[] = [
                    'name' => $propName,
                    'in' => $isPathParam ? 'path' : 'query',
                    'required' => $isPathParam ? true : isset($requiredSet[$propName]),
                    'schema' => is_array($propSchema) ? $propSchema : ['type' => 'string'],
                ];
            }
        }

        foreach (array_keys($pathParams) as $pathParam) {
            if (! isset($emittedNames[$pathParam])) {
                $parameters[] = [
                    'name' => $pathParam,
                    'in' => 'path',
                    'required' => true,
                    'schema' => ['type' => 'string'],
                ];
            }
        }

        return $parameters;
    }

    /**
     * Hoists local `$defs` from an operation schema into OpenAPI `#/components/schemas/*`
     * and rewrites `#/$defs/*` references so every OpenAPI `$ref` resolves cleanly.
     *
     * @param  array<string, mixed>  $schema
     * @param  array<string, array<string, mixed>>  $componentSchemas
     * @return array<string, mixed>
     */
    private function hoistSchemaDefsForOpenApi(array $schema, array &$componentSchemas): array
    {
        $defs = $schema['$defs'] ?? null;
        unset($schema['$defs']);

        if (! is_array($defs) || $defs === []) {
            return $this->prepareSchemaForJson($schema);
        }

        $defKeys = array_map(strval(...), array_keys($defs));
        sort($defKeys, SORT_STRING);

        /** @var array<string, string> $mapping */
        $mapping = [];
        foreach ($defKeys as $localKey) {
            $mapping[$localKey] = $localKey;
        }

        do {
            $changed = false;
            foreach ($defKeys as $localKey) {
                $candidateKey = $mapping[$localKey];
                if (! isset($componentSchemas[$candidateKey])) {
                    continue;
                }

                $rawDef = $defs[$localKey] ?? null;
                if (! is_array($rawDef)) {
                    continue;
                }

                /** @var array<string, mixed> $typedDef */
                $typedDef = $rawDef;
                unset($typedDef['$defs']);
                /** @var array<string, mixed> $rewrittenNode */
                $rewrittenNode = $this->rewriteOpenApiRefs($typedDef, $mapping);
                $rewrittenDef = $this->prepareSchemaForJson($rewrittenNode);

                $existingCanonical = $this->canonicalizer->canonicalizeValue($componentSchemas[$candidateKey]);
                $newCanonical = $this->canonicalizer->canonicalizeValue($rewrittenDef);

                if ($existingCanonical !== $newCanonical) {
                    $mapping[$localKey] = $this->allocateComponentSchemaKey(
                        $localKey,
                        $componentSchemas,
                        $mapping,
                        $localKey,
                    );
                    $changed = true;
                }
            }
        } while ($changed);

        foreach ($defKeys as $localKey) {
            $rawDef = $defs[$localKey] ?? null;
            if (! is_array($rawDef)) {
                continue;
            }

            /** @var array<string, mixed> $typedDef */
            $typedDef = $rawDef;
            unset($typedDef['$defs']);
            /** @var array<string, mixed> $rewrittenNode */
            $rewrittenNode = $this->rewriteOpenApiRefs($typedDef, $mapping);
            $componentSchemas[$mapping[$localKey]] = $this->prepareSchemaForJson($rewrittenNode);
        }

        /** @var array<string, mixed> $rewrittenRoot */
        $rewrittenRoot = $this->rewriteOpenApiRefs($schema, $mapping);

        return $this->prepareSchemaForJson($rewrittenRoot);
    }

    /**
     * @param  array<string, array<string, mixed>>  $componentSchemas
     * @param  array<string, string>  $mapping
     */
    private function allocateComponentSchemaKey(
        string $baseKey,
        array $componentSchemas,
        array $mapping,
        string $currentLocalKey,
    ): string {
        $otherMapped = [];
        foreach ($mapping as $k => $v) {
            if ($k !== $currentLocalKey) {
                $otherMapped[$v] = true;
            }
        }

        $suffix = 2;
        while (isset($componentSchemas[$baseKey.'_'.$suffix]) || isset($otherMapped[$baseKey.'_'.$suffix])) {
            $suffix++;
        }

        return $baseKey.'_'.$suffix;
    }

    /**
     * @param  array<string, string>  $mapping
     */
    private function rewriteOpenApiRefs(mixed $node, array $mapping): mixed
    {
        if (! is_array($node)) {
            return $node;
        }

        if (array_is_list($node)) {
            return array_map(
                fn (mixed $item): mixed => $this->rewriteOpenApiRefs($item, $mapping),
                $node,
            );
        }

        $out = [];
        foreach ($node as $key => $value) {
            $strKey = (string) $key;
            if ($strKey === '$ref' && is_string($value) && str_starts_with($value, '#/$defs/')) {
                $localDefKey = substr($value, strlen('#/$defs/'));
                $out[$strKey] = isset($mapping[$localDefKey])
                    ? '#/components/schemas/'.$mapping[$localDefKey]
                    : $value;

                continue;
            }

            if (in_array($strKey, self::SCHEMA_MAP_KEYS, true) && is_array($value)) {
                $mapped = [];
                foreach ($value as $subKey => $subVal) {
                    $mapped[(string) $subKey] = is_array($subVal)
                        ? $this->rewriteOpenApiRefs($subVal, $mapping)
                        : $subVal;
                }
                $out[$strKey] = $mapped;

                continue;
            }

            $out[$strKey] = is_array($value)
                ? $this->rewriteOpenApiRefs($value, $mapping)
                : $value;
        }

        return $out;
    }

    /**
     * @param  array<string, array<string, mixed>>  $operationsById
     */
    private function buildWireJson(
        array $operationsById,
        ManifestCompilerConfig $config,
        string $manifestJcsHash,
    ): string {
        $wireOperations = [];

        foreach ($operationsById as $opId => $op) {
            $wire = $op['wire'] ?? null;
            if (! is_array($wire)) {
                continue;
            }

            /** @var array<string, mixed> $inputSchema */
            $inputSchema = is_array($op['input_schema'] ?? null) ? $op['input_schema'] : [];
            /** @var array<string, mixed> $outputSchema */
            $outputSchema = is_array($op['output_schema'] ?? null) ? $op['output_schema'] : [];

            $wireOperations[$opId] = [
                'method' => self::stringField($wire, 'method', 'POST'),
                'path' => self::stringField($wire, 'path'),
                'callers' => self::stringListField($wire, 'allowedCallers'),
                'mutation' => self::boolField($wire, 'mutation'),
                'idempotency_policy' => self::stringField($op, 'idempotency_policy'),
                'min_caller_budget_ms' => self::intField($wire, 'minCallerBudgetMs', 201),
                'min_receiver_budget_ms' => self::intField($wire, 'minReceiverBudgetMs', 151),
                'request' => $inputSchema !== [] ? $this->prepareSchemaForJson($inputSchema) : new stdClass,
                'response' => $outputSchema !== [] ? $this->prepareSchemaForJson($outputSchema) : new stdClass,
                'contract_hash' => self::stringField($op, 'contract_hash'),
            ];
        }

        ksort($wireOperations, SORT_STRING);

        $payload = [
            'cell' => $config->cellId,
            'version' => 1,
            'header_prefix' => $config->headerPrefix,
            'manifest_hash' => $manifestJcsHash,
            'operations' => $wireOperations === [] ? new stdClass : $wireOperations,
        ];

        return json_encode($payload, self::JSON_PRETTY_FLAGS)."\n";
    }

    /**
     * @param  list<array<string, mixed>>  $allConsumers
     */
    private function buildAsyncApiYaml(
        array $allConsumers,
        ManifestCompilerConfig $config,
        string $manifestJcsHash,
    ): string {
        /** @var array<string, list<array<string, mixed>>> $byEvent */
        $byEvent = [];

        foreach ($allConsumers as $consumer) {
            $eventType = self::stringField($consumer, 'eventType', self::stringField($consumer, 'event_type'));
            if ($eventType === '') {
                continue;
            }
            $byEvent[$eventType][] = [
                'consumer_name' => self::stringField($consumer, 'consumerName', self::stringField($consumer, 'consumer_name')),
                'module_slug' => self::stringField($consumer, 'module_slug'),
                'handler_class' => self::stringField($consumer, 'handlerClass', self::stringField($consumer, 'handler_class')),
                'max_batch_size' => self::intField($consumer, 'maxBatchSize', self::intField($consumer, 'max_batch_size', 50)),
                'ordered_by_aggregate' => self::boolField($consumer, 'orderedByAggregate', self::boolField($consumer, 'ordered_by_aggregate', true)),
            ];
        }

        ksort($byEvent, SORT_STRING);
        $channels = [];
        foreach ($byEvent as $eventType => $subscribers) {
            usort(
                $subscribers,
                static fn (array $a, array $b): int => strcmp(
                    self::stringField($a, 'consumer_name'),
                    self::stringField($b, 'consumer_name'),
                ),
            );
            $channels[$eventType] = [
                'subscribe' => [
                    'operationId' => 'consume_'.str_replace('.', '_', $eventType),
                    'x-consumers' => $subscribers,
                ],
            ];
        }

        $doc = [
            'asyncapi' => '2.6.0',
            'info' => [
                'title' => sprintf('Cell %s Event Contracts', $config->cellId),
                'version' => '1.0.0',
                'x-cell' => $config->cellId,
                'x-manifest-hash' => $manifestJcsHash,
            ],
            'channels' => $channels === [] ? new stdClass : $channels,
        ];

        return $this->emitYaml($doc, 0)."\n";
    }

    /**
     * @param  array<string, array<string, mixed>>  $operationsById
     */
    private function buildMcpToolsJson(
        array $operationsById,
        ManifestCompilerConfig $config,
        string $manifestJcsHash,
    ): string {
        /** @var array<string, array<string, mixed>> $toolsByName */
        $toolsByName = [];

        foreach ($operationsById as $opId => $op) {
            $mcp = $op['mcp'] ?? null;
            if (! is_array($mcp)) {
                continue;
            }

            $toolName = self::stringField($mcp, 'name');
            /** @var array<string, mixed> $inputSchema */
            $inputSchema = is_array($op['input_schema'] ?? null) ? $op['input_schema'] : [];
            /** @var array<string, mixed> $outputSchema */
            $outputSchema = is_array($op['output_schema'] ?? null) ? $op['output_schema'] : [];

            $permissionKeys = [];
            if (is_array($op['permissions'] ?? null)) {
                foreach ($op['permissions'] as $permEntry) {
                    if (is_array($permEntry)) {
                        $permKey = self::stringField($permEntry, 'permissionKey', self::stringField($permEntry, 'permission_key'));
                        if ($permKey !== '') {
                            $permissionKeys[] = $permKey;
                        }
                    }
                }
            }
            $permissionKeys = array_values(array_unique($permissionKeys));
            sort($permissionKeys, SORT_STRING);

            $isHitl = self::stringField($op, 'hitl_policy') === 'required_confirmation_gate';
            $mutation = self::boolField($op, 'mutation');
            $riskMode = ! $mutation ? 'read' : ($isHitl ? 'mutate_hitl' : 'mutate_auto');
            $pinned = self::boolField($mcp, 'pinnedDiscovery');
            $openWorldHint = self::boolField($mcp, 'openWorldHint');
            $logicalTool = str_contains($toolName, '_')
                ? implode('.', explode('_', $toolName, 2))
                : $toolName.'.execute';
            $moduleSlug = str_replace('-', '_', self::stringField($op, 'module_slug'));

            $requiredTariffSlot = 'plan:base';
            $requiredTariffFeature = null;
            $requiredAppSeat = null;
            if (is_array($op['entitlements'] ?? null)) {
                foreach ($op['entitlements'] as $ent) {
                    if (! is_array($ent)) {
                        continue;
                    }
                    $slot = self::stringField($ent, 'appSlot', self::stringField($ent, 'app_slot'));
                    if ($slot !== '') {
                        if ($requiredTariffSlot === 'plan:base' || ! str_starts_with($slot, 'plan:')) {
                            $requiredTariffSlot = $slot;
                        }
                        if (self::boolField($ent, 'requiresUserSeat', self::boolField($ent, 'requires_user_seat'))
                            && str_starts_with($slot, 'app:')
                            && $requiredAppSeat === null) {
                            $requiredAppSeat = $slot;
                        }
                    }
                    $feat = self::stringField($ent, 'featureKey', self::stringField($ent, 'feature_key'));
                    if ($feat !== '' && $requiredTariffFeature === null) {
                        $requiredTariffFeature = $feat;
                    }
                }
            }

            $descriptorWithoutHash = [
                'schema_version' => 2,
                'name' => $toolName,
                $config->logicalToolExtensionKey => $logicalTool,
                'operation_id' => $opId,
                'handler_fqcn' => self::stringField($op, 'handler_class'),
                'module' => $moduleSlug,
                'owner_cell' => $config->cellId,
                'description' => self::stringField($mcp, 'description'),
                'pinned' => $pinned,
                'deferred' => ! $pinned,
                'cache_scope' => 'principal',
                'risk_mode' => $riskMode,
                'annotations' => [
                    'readOnlyHint' => self::boolField($mcp, 'readOnlyHint'),
                    'destructiveHint' => self::boolField($mcp, 'destructiveHint'),
                    'idempotentHint' => self::boolField($mcp, 'idempotentHint'),
                    'openWorldHint' => $openWorldHint,
                ],
                'confirmation_policy' => [
                    'mode' => $isHitl ? 'required' : 'none',
                    'ttl_seconds' => $isHitl ? 300 : null,
                    'four_eyes_required' => false,
                ],
                'required_tariff_slot' => $requiredTariffSlot,
                'required_tariff_feature' => $requiredTariffFeature,
                'required_app_seat' => $requiredAppSeat,
                'required_permissions' => $permissionKeys,
                'taint_category' => $openWorldHint ? 'external_egress' : 'safe_internal',
                'schema_sha256' => null,
                'input_schema' => $inputSchema !== []
                    ? $this->prepareSchemaForJson($inputSchema)
                    : ['type' => 'object', 'additionalProperties' => false, 'properties' => new stdClass],
                'output_schema' => $outputSchema !== []
                    ? $this->prepareSchemaForJson($outputSchema)
                    : ['type' => 'object', 'additionalProperties' => false, 'properties' => new stdClass],
            ];

            $toolContractHash = JcsDigest::ofCanonical(
                $this->canonicalizer->canonicalizeValue($descriptorWithoutHash, true),
            )->value;

            $toolsByName[$toolName] = $descriptorWithoutHash + ['contract_hash' => $toolContractHash];
        }

        ksort($toolsByName, SORT_STRING);
        $toolsList = array_values($toolsByName);

        $seedBytes = hash('sha256', $config->ed25519SigningSeed, true);
        $keyPair = sodium_crypto_sign_seed_keypair($seedBytes);
        $publicKeyB64 = base64_encode(sodium_crypto_sign_publickey($keyPair));
        $secretKey = sodium_crypto_sign_secretkey($keyPair);

        $unsignedCatalog = [
            'schema_version' => 2,
            'cell' => $config->cellId,
            'protocol_version' => $config->mcpProtocolVersion,
            'manifest_hash' => $manifestJcsHash,
            'ed25519_key_id' => $config->ed25519KeyId,
            'ed25519_public_key' => $publicKeyB64,
            'tools' => $toolsList,
        ];
        $canonicalCatalog = $this->canonicalizer->canonicalizeValue($unsignedCatalog, true);
        $signatureB64 = base64_encode(sodium_crypto_sign_detached($canonicalCatalog, $secretKey));
        sodium_memzero($secretKey);
        sodium_memzero($keyPair);

        $payload = [
            'schema_version' => 2,
            'cell' => $config->cellId,
            'protocol_version' => $config->mcpProtocolVersion,
            'manifest_hash' => $manifestJcsHash,
            'ed25519_key_id' => $config->ed25519KeyId,
            'ed25519_public_key' => $publicKeyB64,
            'ed25519_signature' => $signatureB64,
            'tools' => $toolsList,
        ];

        return json_encode($payload, self::JSON_PRETTY_FLAGS)."\n";
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    private function normalizeMapList(array $items): array
    {
        $normalized = [];
        foreach ($items as $item) {
            /** @var array<string, mixed> $sorted */
            $sorted = $this->sortKeysRecursively($item);
            $normalized[] = $sorted;
        }

        usort(
            $normalized,
            fn (array $a, array $b): int => strcmp(
                $this->canonicalizer->canonicalizeValue($a),
                $this->canonicalizer->canonicalizeValue($b),
            ),
        );

        return $normalized;
    }

    /**
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     */
    private function sortSchemaKeysRecursively(array $schema): array
    {
        /** @var array<string, mixed> $sorted */
        $sorted = $this->sortKeysRecursively($schema);

        return $sorted;
    }

    private function sortKeysRecursively(mixed $value): mixed
    {
        if (! is_array($value) || $value === []) {
            return $value;
        }

        if (array_is_list($value)) {
            return array_map($this->sortKeysRecursively(...), $value);
        }

        $copy = [];
        foreach ($value as $k => $v) {
            $copy[(string) $k] = $this->sortKeysRecursively($v);
        }
        ksort($copy, SORT_STRING);

        return $copy;
    }

    /**
     * Preserves empty map containers (`modules`, `operations`, `rest`, `wire`, `mcp`, `properties`)
     * as `stdClass` so JSON / JCS encodes `{}` rather than `[]`.
     *
     * @param  array<string, mixed>  $manifest
     * @return array<string, mixed>
     */
    private function prepareForJsonEncoding(array $manifest): array
    {
        $out = $manifest;
        foreach (['modules', 'operations'] as $topMapKey) {
            if (isset($out[$topMapKey]) && is_array($out[$topMapKey])) {
                if ($out[$topMapKey] === []) {
                    $out[$topMapKey] = new stdClass;
                } elseif ($topMapKey === 'operations') {
                    $preparedOps = [];
                    foreach ($out['operations'] as $opId => $opVal) {
                        if (is_array($opVal)) {
                            if (isset($opVal['input_schema']) && is_array($opVal['input_schema']) && $opVal['input_schema'] !== []) {
                                /** @var array<string, mixed> $inS */
                                $inS = $opVal['input_schema'];
                                $opVal['input_schema'] = $this->prepareSchemaForJson($inS);
                            }
                            if (isset($opVal['output_schema']) && is_array($opVal['output_schema']) && $opVal['output_schema'] !== []) {
                                /** @var array<string, mixed> $outS */
                                $outS = $opVal['output_schema'];
                                $opVal['output_schema'] = $this->prepareSchemaForJson($outS);
                            }
                        }
                        $preparedOps[(string) $opId] = $opVal;
                    }
                    $out['operations'] = $preparedOps;
                }
            }
        }

        if (isset($out['routes']) && is_array($out['routes'])) {
            $routes = $out['routes'];
            foreach (['rest', 'wire', 'mcp'] as $surface) {
                if (array_key_exists($surface, $routes) && $routes[$surface] === []) {
                    $routes[$surface] = new stdClass;
                }
            }
            $out['routes'] = $routes;
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     */
    private function prepareSchemaForJson(array $schema): array
    {
        $result = [];
        foreach ($schema as $key => $value) {
            $strKey = $key;
            if (in_array($strKey, self::SCHEMA_MAP_KEYS, true) && is_array($value)) {
                if ($value === []) {
                    $result[$strKey] = new stdClass;
                } else {
                    $mapped = [];
                    foreach ($value as $subKey => $subVal) {
                        $mapped[(string) $subKey] = is_array($subVal)
                            ? $this->prepareSchemaNodeMixed($subVal)
                            : $subVal;
                    }
                    $result[$strKey] = $mapped;
                }

                continue;
            }

            $result[$strKey] = is_array($value)
                ? $this->prepareSchemaNodeMixed($value)
                : $value;
        }

        return $result;
    }

    /**
     * @param  array<array-key, mixed>  $node
     * @return array<array-key, mixed>
     */
    private function prepareSchemaNodeMixed(array $node): array
    {
        if (array_is_list($node)) {
            $out = [];
            foreach ($node as $item) {
                $out[] = is_array($item) ? $this->prepareSchemaNodeMixed($item) : $item;
            }

            return $out;
        }

        /** @var array<string, mixed> $assoc */
        $assoc = $node;

        return $this->prepareSchemaForJson($assoc);
    }

    private function exportPhpValue(mixed $value, int $indent): string
    {
        if ($value === null) {
            return 'null';
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if (is_int($value)) {
            return (string) $value;
        }

        if (is_float($value)) {
            return var_export($value, true);
        }

        if (is_string($value)) {
            return var_export($value, true);
        }

        if ($value instanceof stdClass) {
            return '[]';
        }

        if (! is_array($value)) {
            throw new InvalidArgumentException('Unsupported value type in PHP manifest export.');
        }

        if ($value === []) {
            return '[]';
        }

        $pad = str_repeat('    ', $indent);
        $childPad = str_repeat('    ', $indent + 1);
        $isList = array_is_list($value);
        $lines = [];

        foreach ($value as $k => $v) {
            $exportedVal = $this->exportPhpValue($v, $indent + 1);
            if ($isList) {
                $lines[] = $childPad.$exportedVal.',';
            } else {
                $exportedKey = is_int($k) ? (string) $k : var_export($k, true);
                $lines[] = $childPad.$exportedKey.' => '.$exportedVal.',';
            }
        }

        return "[\n".implode("\n", $lines)."\n".$pad.']';
    }

    private function emitYaml(mixed $value, int $indent): string
    {
        if ($value instanceof stdClass) {
            return '{}';
        }

        if ($value === null) {
            return 'null';
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        if (is_string($value)) {
            return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        }

        if (! is_array($value)) {
            throw new InvalidArgumentException('Unsupported value type in YAML serializer.');
        }

        if ($value === []) {
            return '[]';
        }

        $pad = str_repeat('  ', $indent);

        if (array_is_list($value)) {
            $lines = [];
            foreach ($value as $item) {
                if ($this->isYamlScalarOrEmpty($item)) {
                    $lines[] = $pad.'- '.$this->emitYaml($item, $indent + 1);
                } else {
                    $nested = $this->emitYaml($item, $indent + 1);
                    $trimmedNested = ltrim($nested, ' ');
                    $lines[] = $pad.'- '.$trimmedNested;
                }
            }

            return implode("\n", $lines);
        }

        $lines = [];
        foreach ($value as $k => $v) {
            $keyStr = $this->emitYamlKey((string) $k);
            if ($this->isYamlScalarOrEmpty($v)) {
                $lines[] = $pad.$keyStr.': '.$this->emitYaml($v, $indent + 1);
            } else {
                $lines[] = $pad.$keyStr.":\n".$this->emitYaml($v, $indent + 1);
            }
        }

        return implode("\n", $lines);
    }

    private function emitYamlKey(string $key): string
    {
        if (preg_match('/^[A-Za-z][A-Za-z0-9_-]*$/D', $key) === 1
            && ! in_array(strtolower($key), ['true', 'false', 'null', 'yes', 'no', 'on', 'off'], true)) {
            return $key;
        }

        return json_encode($key, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    private function isYamlScalarOrEmpty(mixed $val): bool
    {
        if ($val instanceof stdClass) {
            return true;
        }

        if (is_array($val)) {
            return $val === [];
        }

        return true;
    }

    /**
     * @param  array<array-key, mixed>  $map
     */
    private static function stringField(array $map, string $key, string $default = ''): string
    {
        $val = $map[$key] ?? null;

        return is_string($val) ? $val : $default;
    }

    /**
     * @param  array<array-key, mixed>  $map
     */
    private static function intField(array $map, string $key, int $default = 0): int
    {
        $val = $map[$key] ?? null;

        return is_int($val) ? $val : $default;
    }

    /**
     * @param  array<array-key, mixed>  $map
     */
    private static function boolField(array $map, string $key, bool $default = false): bool
    {
        $val = $map[$key] ?? null;

        return is_bool($val) ? $val : $default;
    }

    /**
     * @param  array<array-key, mixed>  $map
     * @return list<string>
     */
    private static function stringListField(array $map, string $key): array
    {
        $raw = $map[$key] ?? null;
        if (! is_array($raw)) {
            return [];
        }

        $out = [];
        foreach ($raw as $entry) {
            if (is_string($entry)) {
                $out[] = $entry;
            }
        }

        return $out;
    }

    private function resolveDefaultAppManifestV2SchemaJson(): string
    {
        $schemaPath = dirname(__DIR__, 4).'/contracts/_shared/app-manifest.v2.schema.json';
        if (! is_file($schemaPath)) {
            throw new RuntimeException(sprintf('App manifest v2 schema file not found at "%s".', $schemaPath));
        }
        $raw = file_get_contents($schemaPath);
        if (! is_string($raw) || trim($raw) === '') {
            throw new RuntimeException('Unable to read app-manifest.v2.schema.json.');
        }

        return $raw;
    }

    private function prepareAppManifestForJson(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if ($value === []) {
            return [];
        }
        if (array_is_list($value)) {
            return array_map(
                fn (mixed $item): mixed => $this->prepareAppManifestForJson($item),
                $value,
            );
        }

        ksort($value, SORT_STRING);
        $obj = new stdClass;
        foreach ($value as $k => $v) {
            $obj->{(string) $k} = $this->prepareAppManifestForJson($v);
        }

        return $obj;
    }

    /**
     * @param  array<string, mixed>  $schema
     */
    private function assertDraft202012Node(mixed $instance, array $schema, string $path): void
    {
        if (array_key_exists('const', $schema) && $instance !== $schema['const']) {
            throw new InvalidArgumentException(sprintf(
                'Manifest validation failed at %s: value does not match required constant.',
                $path,
            ));
        }

        if (isset($schema['enum']) && is_array($schema['enum']) && ! in_array($instance, $schema['enum'], true)) {
            throw new InvalidArgumentException(sprintf(
                'Manifest validation failed at %s: value is outside allowed enum.',
                $path,
            ));
        }

        if (isset($schema['type'])) {
            $types = is_array($schema['type']) ? $schema['type'] : [$schema['type']];
            $matchedType = false;
            foreach ($types as $t) {
                if (
                    ($t === 'null' && $instance === null)
                    || ($t === 'boolean' && is_bool($instance))
                    || ($t === 'integer' && is_int($instance))
                    || ($t === 'number' && (is_int($instance) || is_float($instance)))
                    || ($t === 'string' && is_string($instance))
                    || ($t === 'array' && is_array($instance) && array_is_list($instance))
                    || ($t === 'object' && $instance instanceof stdClass)
                ) {
                    $matchedType = true;
                    break;
                }
            }
            if (! $matchedType) {
                throw new InvalidArgumentException(sprintf(
                    'Manifest validation failed at %s: unexpected JSON type.',
                    $path,
                ));
            }
        }

        if (is_string($instance)) {
            if (isset($schema['minLength']) && is_int($schema['minLength']) && mb_strlen($instance) < $schema['minLength']) {
                throw new InvalidArgumentException(sprintf('Manifest validation failed at %s: string shorter than minLength.', $path));
            }
            if (isset($schema['maxLength']) && is_int($schema['maxLength']) && mb_strlen($instance) > $schema['maxLength']) {
                throw new InvalidArgumentException(sprintf('Manifest validation failed at %s: string exceeds maxLength.', $path));
            }
            if (isset($schema['pattern']) && is_string($schema['pattern'])) {
                $delim = '~';
                $escaped = str_replace($delim, '\\'.$delim, $schema['pattern']);
                if (preg_match($delim.$escaped.$delim.'u', $instance) !== 1) {
                    throw new InvalidArgumentException(sprintf(
                        'Manifest validation failed at %s: string "%s" does not match pattern %s.',
                        $path,
                        $instance,
                        $schema['pattern'],
                    ));
                }
            }
        }

        if (is_int($instance)) {
            if (isset($schema['minimum']) && is_int($schema['minimum']) && $instance < $schema['minimum']) {
                throw new InvalidArgumentException(sprintf('Manifest validation failed at %s: integer below minimum.', $path));
            }
            if (isset($schema['maximum']) && is_int($schema['maximum']) && $instance > $schema['maximum']) {
                throw new InvalidArgumentException(sprintf('Manifest validation failed at %s: integer above maximum.', $path));
            }
        }

        if (is_array($instance) && array_is_list($instance)) {
            if (isset($schema['minItems']) && is_int($schema['minItems']) && count($instance) < $schema['minItems']) {
                throw new InvalidArgumentException(sprintf('Manifest validation failed at %s: array below minItems.', $path));
            }
            if (isset($schema['maxItems']) && is_int($schema['maxItems']) && count($instance) > $schema['maxItems']) {
                throw new InvalidArgumentException(sprintf('Manifest validation failed at %s: array above maxItems.', $path));
            }
            if (isset($schema['items']) && is_array($schema['items'])) {
                /** @var array<string, mixed> $itemSchema */
                $itemSchema = $schema['items'];
                foreach ($instance as $idx => $itemVal) {
                    $this->assertDraft202012Node($itemVal, $itemSchema, sprintf('%s[%d]', $path, $idx));
                }
            }
        }

        if ($instance instanceof stdClass) {
            /** @var array<string, mixed> $objVars */
            $objVars = get_object_vars($instance);

            if (isset($schema['required']) && is_array($schema['required'])) {
                foreach ($schema['required'] as $reqProp) {
                    if (is_string($reqProp) && ! array_key_exists($reqProp, $objVars)) {
                        throw new InvalidArgumentException(sprintf(
                            'Manifest validation failed at %s: missing required property "%s".',
                            $path,
                            $reqProp,
                        ));
                    }
                }
            }

            /** @var array<string, mixed> $propsSchema */
            $propsSchema = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];

            if (($schema['additionalProperties'] ?? true) === false) {
                foreach (array_keys($objVars) as $propKey) {
                    if (! array_key_exists($propKey, $propsSchema)) {
                        throw new InvalidArgumentException(sprintf(
                            'Manifest validation failed at %s: additional property "%s" is forbidden.',
                            $path,
                            $propKey,
                        ));
                    }
                }
            }

            foreach ($propsSchema as $propName => $propSubSchema) {
                if (array_key_exists($propName, $objVars) && is_array($propSubSchema)) {
                    /** @var array<string, mixed> $typedSub */
                    $typedSub = $propSubSchema;
                    $this->assertDraft202012Node($objVars[$propName], $typedSub, $path.'.'.$propName);
                }
            }
        }

        if (isset($schema['allOf']) && is_array($schema['allOf'])) {
            foreach ($schema['allOf'] as $idx => $branch) {
                if (! is_array($branch)) {
                    continue;
                }
                /** @var array<string, mixed> $typedBranch */
                $typedBranch = $branch;
                if (isset($typedBranch['if']) && is_array($typedBranch['if'])) {
                    /** @var array<string, mixed> $ifSchema */
                    $ifSchema = $typedBranch['if'];
                    if ($this->matchesDraft202012Node($instance, $ifSchema)) {
                        if (isset($typedBranch['then']) && is_array($typedBranch['then'])) {
                            /** @var array<string, mixed> $thenSchema */
                            $thenSchema = $typedBranch['then'];
                            $this->assertDraft202012Node($instance, $thenSchema, sprintf('%s.allOf[%d].then', $path, $idx));
                        }
                    } elseif (isset($typedBranch['else']) && is_array($typedBranch['else'])) {
                        /** @var array<string, mixed> $elseSchema */
                        $elseSchema = $typedBranch['else'];
                        $this->assertDraft202012Node($instance, $elseSchema, sprintf('%s.allOf[%d].else', $path, $idx));
                    }

                    continue;
                }
                $this->assertDraft202012Node($instance, $typedBranch, sprintf('%s.allOf[%d]', $path, $idx));
            }
        }
    }

    /**
     * @param  array<string, mixed>  $schema
     */
    private function matchesDraft202012Node(mixed $instance, array $schema): bool
    {
        try {
            $this->assertDraft202012Node($instance, $schema, '$if');

            return true;
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    /**
     * @param  array<string, mixed>  $manifest
     */
    private function assertAppManifestV2Semantics(array $manifest): void
    {
        $slug = self::stringField($manifest, 'slug');
        $deliveryTier = self::stringField($manifest, 'delivery_tier');
        $kebabSlug = str_replace('_', '-', $slug);

        /** @var array<string, mixed>|null $licensing */
        $licensing = is_array($manifest['licensing'] ?? null) ? $manifest['licensing'] : null;
        if ($licensing === null || ($licensing['owner_bypass_forbidden'] ?? null) !== true) {
            throw new InvalidArgumentException('App manifest v2 must enforce licensing.owner_bypass_forbidden === true.');
        }

        $tablePrefix = null;
        if ($deliveryTier === 'native_vertical') {
            /** @var array<string, mixed>|null $dbBlock */
            $dbBlock = is_array($manifest['database'] ?? null) ? $manifest['database'] : null;
            if ($dbBlock === null) {
                throw new InvalidArgumentException('native_vertical manifest must declare a database object.');
            }
            $expectedSchema = 'vert_'.$slug;
            if (self::stringField($dbBlock, 'schema_name') !== $expectedSchema) {
                throw new InvalidArgumentException(sprintf(
                    'native_vertical "%s" must declare database.schema_name === "%s".',
                    $slug,
                    $expectedSchema,
                ));
            }
            $expectedSchemaSet = 'vert-'.$kebabSlug;
            if (self::stringField($dbBlock, 'schema_set_name') !== $expectedSchemaSet) {
                throw new InvalidArgumentException(sprintf(
                    'native_vertical "%s" must declare database.schema_set_name === "%s".',
                    $slug,
                    $expectedSchemaSet,
                ));
            }
            if (($dbBlock['zero_runtime_ddl'] ?? null) !== true) {
                throw new InvalidArgumentException('native_vertical manifest must enforce database.zero_runtime_ddl === true.');
            }
            $tablePrefix = self::stringField($dbBlock, 'table_prefix');

            $expectedRestPrefix = '/api/v1/apps/'.$kebabSlug;
            if (self::stringField($manifest, 'rest_prefix') !== $expectedRestPrefix) {
                throw new InvalidArgumentException(sprintf(
                    'native_vertical "%s" must declare rest_prefix === "%s".',
                    $slug,
                    $expectedRestPrefix,
                ));
            }
        }

        $localTypeKeys = [];
        foreach (($manifest['entity_types'] ?? []) as $entitySpec) {
            if (! is_array($entitySpec)) {
                continue;
            }
            $typeKey = self::stringField($entitySpec, 'type_key');
            $parts = explode('.', $typeKey, 2);
            if (count($parts) !== 2 || $parts[0] !== $slug) {
                throw new InvalidArgumentException(sprintf(
                    'entity_types[*].type_key "%s" must use canonical prefix "%s.<entity>".',
                    $typeKey,
                    $slug,
                ));
            }
            if (str_starts_with($parts[0], 'vert_') || str_starts_with($parts[1], 'vert_')) {
                throw new InvalidArgumentException(sprintf(
                    'entity_types[*].type_key "%s" must not leak schema prefix "vert_".',
                    $typeKey,
                ));
            }
            if ($tablePrefix !== null && $tablePrefix !== '' && str_starts_with($parts[1], $tablePrefix)) {
                throw new InvalidArgumentException(sprintf(
                    'entity_types[*].type_key "%s" must not leak table_prefix "%s".',
                    $typeKey,
                    $tablePrefix,
                ));
            }
            if (isset($localTypeKeys[$typeKey])) {
                throw new InvalidArgumentException(sprintf('Duplicate entity type_key "%s" inside manifest "%s".', $typeKey, $slug));
            }
            $localTypeKeys[$typeKey] = true;
        }

        $localPerms = [];
        $permBlock = $manifest['permissions'] ?? null;
        if (is_array($permBlock) && is_array($permBlock['catalog'] ?? null)) {
            foreach ($permBlock['catalog'] as $permSpec) {
                if (! is_array($permSpec)) {
                    continue;
                }
                $permKey = self::stringField($permSpec, 'key');
                if (isset($localPerms[$permKey])) {
                    throw new InvalidArgumentException(sprintf('Duplicate permission key "%s" inside manifest "%s".', $permKey, $slug));
                }
                $localPerms[$permKey] = true;
            }
        }

        $localPlacements = [];
        foreach (($manifest['placements'] ?? []) as $placementSpec) {
            if (! is_array($placementSpec)) {
                continue;
            }
            $placementCode = self::stringField($placementSpec, 'placement_code');
            if (isset($localPlacements[$placementCode])) {
                throw new InvalidArgumentException(sprintf('Duplicate placement_code "%s" inside manifest "%s".', $placementCode, $slug));
            }
            $localPlacements[$placementCode] = true;
        }

        $localTools = [];
        $opsBlock = $manifest['operations'] ?? null;
        if (is_array($opsBlock) && is_array($opsBlock['mcp_tools'] ?? null)) {
            foreach ($opsBlock['mcp_tools'] as $toolSpec) {
                if (! is_array($toolSpec)) {
                    continue;
                }
                $toolName = self::stringField($toolSpec, 'name');
                if (isset($localTools[$toolName])) {
                    throw new InvalidArgumentException(sprintf('Duplicate mcp_tool "%s" inside manifest "%s".', $toolName, $slug));
                }
                $localTools[$toolName] = true;
            }
        }
    }
}
