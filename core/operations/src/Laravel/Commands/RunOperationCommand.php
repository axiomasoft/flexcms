<?php

declare(strict_types=1);

namespace Flex\Operations\Laravel\Commands;

use Flex\Access\Principal as AccessPrincipal;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\Contracts\StaffPrincipalLookup;
use Flex\Foundation\Context\Data\AccountRef;
use Flex\Foundation\Context\Data\TenantContext;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Data\Laravel\JsonDocuments;
use Flex\Foundation\Invocation\Data\InvocationMetadata;
use Flex\Operations\Definition\Contracts\OperationRegistry;
use Flex\Operations\Errors\Exceptions\ApiError;
use Flex\Operations\Invocation\Data\ClientInvocationContext;
use Flex\Operations\Invocation\Data\OperationInvocation;
use Flex\Operations\OperationBus;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Thin CLI adapter dispatching registered v2 operations through OperationBus.
 */
final class RunOperationCommand extends Command
{
    protected $signature = 'flex:op:run
        {operation : Operation ID (e.g. cms.page.list)}
        {--input= : JSON object payload}
        {--param=* : Path parameter in key=value format}
        {--idempotency-key= : Optional idempotency key}
        {--principal-id= : Principal UUID}
        {--principal-kind=staff : Principal kind (staff|ai_agent)}
        {--agent-client-id= : Agent client identifier (required for ai_agent)}
        {--delegating-user-id= : Delegating user UUID for ai_agent}
        {--json : Emit machine-readable JSON output}';

    protected $description = 'Executes a registered v2 operation through OperationBus.';

    public function handle(OperationRegistry $registry, OperationBus $bus): int
    {
        $operationId = $this->argument('operation');
        $operation = $registry->find('v2', $operationId);
        if ($operation === null) {
            return $this->emitError($operationId, 404, 'operations.operation_not_found', "Operation '{$operationId}' not found.");
        }

        if (! $this->laravel->bound(ExecutionContext::class)) {
            return $this->emitError($operationId, 403, 'operations.context_required', 'ExecutionContext is not bound.');
        }

        $bound = $this->laravel->make(ExecutionContext::class);
        $cliExec = new ExecutionContext(
            installationId: $bound->installationId,
            tenantId: $bound->tenantId,
            isolationMode: $bound->isolationMode,
            scope: $bound->scope,
            locale: $bound->locale,
            channel: 'cli',
            restoreEpoch: $bound->restoreEpoch,
            appId: $bound->appId,
        );

        $rawInput = $this->option('input');
        $decoded = is_string($rawInput) && trim($rawInput) !== '' ? json_decode($rawInput, true) : [];
        if (! is_array($decoded)) {
            return $this->emitError($operationId, 422, 'operations.invalid_request', 'Input must be a valid JSON object.');
        }

        $parameters = [];
        $rawParams = $this->option('param');
        foreach ($rawParams as $entry) {
            if (is_string($entry) && str_contains($entry, '=')) {
                [$k, $v] = explode('=', $entry, 2);
                if ($k !== '') {
                    $parameters[$k] = $v;
                }
            }
        }

        $principalKind = is_string($this->option('principal-kind')) ? $this->option('principal-kind') : 'staff';
        $principalId = is_string($this->option('principal-id')) ? trim($this->option('principal-id')) : '';
        $idempotencyKey = is_string($this->option('idempotency-key')) && trim($this->option('idempotency-key')) !== ''
            ? trim($this->option('idempotency-key'))
            : null;
        $agentClientId = is_string($this->option('agent-client-id')) && trim($this->option('agent-client-id')) !== ''
            ? trim($this->option('agent-client-id'))
            : null;
        $delegatingUserId = is_string($this->option('delegating-user-id')) && trim($this->option('delegating-user-id')) !== ''
            ? trim($this->option('delegating-user-id'))
            : ($principalId !== '' ? $principalId : null);

        if ($principalId === '') {
            return $this->emitError($operationId, 401, 'operations.authentication_required', 'Option --principal-id is required.');
        }

        $principal = $this->resolvePrincipal($cliExec, $principalKind, $principalId, $agentClientId, $delegatingUserId);
        if (! $principal instanceof Principal) {
            return $this->emitError($operationId, 403, 'operations.access_denied', 'Principal could not be resolved or is inactive.');
        }

        $clientId = $principalKind === 'ai_agent' ? ($agentClientId ?? 'cli-agent') : 'cli-staff';
        $tenantId = $cliExec->tenantId !== '' ? $cliExec->tenantId : '00000000-0000-7000-8000-000000000000';
        $tenant = new TenantContext(
            new AccountRef($tenantId, 'default', 'active', [], []),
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
        $reqCtx = new ClientInvocationContext(
            tenantContext: $tenant,
            authenticatedPrincipal: $principal,
            requestMetadata: $metadata,
            client: $clientId,
        );

        $invocation = new OperationInvocation(
            operation: $operation,
            context: $reqCtx,
            input: JsonDocuments::capture($decoded),
            parameters: $parameters,
            idempotencyKey: $idempotencyKey,
            clientId: $clientId,
        );

        try {
            $result = $bus->dispatch($invocation, $cliExec, $idempotencyKey);
        } catch (ApiError $error) {
            return $this->emitError($operationId, $error->status, $error->errorCode, $error->getMessage());
        }

        $payload = [
            'ok' => true,
            'operation' => $operation->id,
            'data' => JsonDocuments::array($result->data),
            'replayed' => $result->replayed,
        ];

        $this->output->writeln(json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }

    private function resolvePrincipal(
        ExecutionContext $exec,
        string $kind,
        string $principalId,
        ?string $agentClientId,
        ?string $delegatingUserId,
    ): ?Principal {
        if ($kind === 'ai_agent') {
            if ($agentClientId === null || $delegatingUserId === null) {
                return null;
            }

            return AccessPrincipal::aiAgent(
                id: $principalId,
                agentClientId: $agentClientId,
                delegatingUserId: $delegatingUserId,
                tenantId: $exec->tenantId,
            );
        }

        if ($this->laravel->bound(StaffPrincipalLookup::class)) {
            return $this->laravel->make(StaffPrincipalLookup::class)->findActiveById($exec->installationId, $principalId);
        }

        return AccessPrincipal::staff($principalId, $exec->tenantId);
    }

    private function emitError(string $operationId, int $status, string $errorCode, string $message): int
    {
        $payload = [
            'ok' => false,
            'operation' => $operationId,
            'status' => $status,
            'errorCode' => $errorCode,
            'message' => $message,
        ];
        $this->output->writeln(json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        return self::FAILURE;
    }
}
