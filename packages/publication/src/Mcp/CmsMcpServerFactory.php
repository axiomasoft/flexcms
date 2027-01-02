<?php

declare(strict_types=1);

namespace Flex\Publication\Mcp;

use Flex\Access\Enums\PrincipalKind;
use Flex\Access\Principal as AccessPrincipal;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\Contracts\StaffPrincipalLookup;
use Flex\Foundation\Context\Data\AccountRef;
use Flex\Foundation\Context\Data\TenantContext;
use Flex\Foundation\Context\Data\WorkspaceRef;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Data\Laravel\JsonDocuments;
use Flex\Foundation\Invocation\Data\InvocationMetadata;
use Flex\Operations\Definition\Contracts\OperationRegistry;
use Flex\Operations\Invocation\Data\ClientInvocationContext;
use Flex\Operations\Invocation\Data\OperationInvocation;
use Flex\Operations\OperationBus;
use Flex\Tools\Mcp\McpServer;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Builds the canonical FlexCMS {@see McpServer} as a thin adapter over {@see OperationBus},
 * registering every compiled v2 operation with `$operation->mcp === true`.
 */
final readonly class CmsMcpServerFactory
{
    public function __construct(
        private Application $app,
    ) {}

    public function build(?Connection $auditConnection = null): McpServer
    {
        $server = new McpServer(
            serverName: 'FlexCMS MCP',
            serverVersion: '2.0.0',
            auditConnection: $auditConnection,
        );

        $registry = $this->app->make(OperationRegistry::class);

        foreach ($registry->all('v2') as $operation) {
            if (! $operation->mcp) {
                continue;
            }

            $server->registerOperation(
                $operation,
                function (
                    array $args,
                    PrincipalKind $kind,
                    string $principalId,
                    ?string $agentClientId,
                    ?Principal $principal = null,
                ) use ($operation): array {
                    if (! $this->app->bound(ExecutionContext::class)) {
                        throw new RuntimeException('ExecutionContext is not bound for the active site.');
                    }
                    $bound = $this->app->make(ExecutionContext::class);
                    $mcpExec = new ExecutionContext(
                        installationId: $bound->installationId,
                        tenantId: $bound->tenantId,
                        isolationMode: $bound->isolationMode,
                        scope: $bound->scope,
                        locale: $bound->locale,
                        channel: 'mcp',
                        restoreEpoch: $bound->restoreEpoch,
                        appId: $bound->appId,
                    );

                    $resolvedPrincipal = $this->resolvePrincipal($mcpExec, $kind, $principalId, $agentClientId, $principal);
                    $clientId = $kind === PrincipalKind::AiAgent
                        ? ($agentClientId ?? 'flexcms-mcp-client')
                        : 'mcp-staff';

                    $tenantId = $mcpExec->tenantId !== '' ? $mcpExec->tenantId : '00000000-0000-7000-8000-000000000000';
                    $tenant = new TenantContext(
                        new AccountRef($tenantId, 'default', 'active', [], []),
                        workspace: $mcpExec->scope->scopeId !== ''
                            ? new WorkspaceRef($mcpExec->scope->scopeId, $mcpExec->scope->scopeId, $mcpExec->scope->scopeType, '/'.$mcpExec->scope->scopeId, null)
                            : null,
                        boxed: true,
                    );
                    $metadata = new InvocationMetadata(
                        requestId: (string) Str::uuid7(),
                        version: $operation->version,
                        operationId: $operation->id,
                        method: $operation->method,
                        correlationId: (string) Str::uuid7(),
                        accept: 'application/json',
                    );
                    $requestContext = new ClientInvocationContext(
                        tenantContext: $tenant,
                        authenticatedPrincipal: $resolvedPrincipal,
                        requestMetadata: $metadata,
                        client: $clientId,
                    );

                    $parameters = [];
                    preg_match_all('/\{([a-zA-Z_][a-zA-Z0-9_]*)\}/', $operation->path, $matches);
                    foreach ($matches[1] as $paramName) {
                        if (isset($args[$paramName]) && is_scalar($args[$paramName])) {
                            $parameters[$paramName] = (string) $args[$paramName];
                        }
                    }

                    $idempotencyKey = null;
                    if (is_string($args['idempotencyKey'] ?? null) && $args['idempotencyKey'] !== '') {
                        $idempotencyKey = $args['idempotencyKey'];
                        $schemaProps = JsonDocuments::map($operation->requestSchema)['properties'] ?? [];
                        if (! is_array($schemaProps) || ! array_key_exists('idempotencyKey', $schemaProps)) {
                            unset($args['idempotencyKey']);
                        }
                    } elseif (is_string($args['operationKey'] ?? null) && $args['operationKey'] !== '') {
                        $idempotencyKey = $args['operationKey'];
                    }

                    $invocation = new OperationInvocation(
                        operation: $operation,
                        context: $requestContext,
                        input: JsonDocuments::capture($args),
                        parameters: $parameters,
                        idempotencyKey: $idempotencyKey,
                        clientId: $clientId,
                    );

                    $result = $this->app->make(OperationBus::class)->dispatch($invocation, $mcpExec, $idempotencyKey);

                    /** @var array<string, mixed> $data */
                    $data = JsonDocuments::array($result->data);

                    return $data;
                },
            );
        }

        $server->addResourceProvider($this->app->make(CmsMcpResourceProvider::class));
        $server->addPromptProvider($this->app->make(CmsMcpPromptProvider::class));

        return $server;
    }

    private function resolvePrincipal(
        ExecutionContext $exec,
        PrincipalKind $kind,
        string $principalId,
        ?string $agentClientId,
        ?Principal $principal,
    ): Principal {
        if ($kind === PrincipalKind::AiAgent) {
            if ($principal instanceof AccessPrincipal && $principal->kind === PrincipalKind::AiAgent) {
                return $principal;
            }

            return AccessPrincipal::aiAgent(
                id: $principalId,
                agentClientId: $agentClientId ?? 'flexcms-mcp-client',
                delegatingUserId: $principalId,
                tenantId: $exec->tenantId,
            );
        }

        if ($principal instanceof Principal) {
            return $principal;
        }

        if ($this->app->bound(StaffPrincipalLookup::class)) {
            $found = $this->app->make(StaffPrincipalLookup::class)->findActiveById($exec->installationId, $principalId);
            if ($found instanceof Principal) {
                return $found;
            }
        }

        return AccessPrincipal::staff($principalId, $exec->tenantId);
    }
}
