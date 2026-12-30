<?php

declare(strict_types=1);

namespace FlexCMS\Runtime\Operations;

use Closure;
use FlexCMS\Kernel\Database\ExternalIoGuard;
use FlexCMS\Kernel\Database\TenantSqlTransaction;
use FlexCMS\Kernel\Json\JcsCanonicalizer;
use FlexCMS\Kernel\Json\JcsDigest;
use FlexCMS\Kernel\Problem\DomainProblem;
use FlexCMS\Kernel\Problem\ProblemCategory;
use FlexCMS\Kernel\Scope\ScopeContext;
use FlexCMS\Operations\Invocation\Contracts\OperationInvoker;
use FlexCMS\Operations\Invocation\Data\OperationInvocation;
use FlexCMS\Operations\Invocation\Data\OperationResult;
use FlexCMS\Runtime\Enums\RuntimeTopology;
use FlexCMS\Runtime\Json\StrictJsonLexicalGuard;
use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;
use JsonSerializable;
use LogicException;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Universal 3-phase operation execution engine (ADR-N03, S01-S04).
 *
 * 1. `Tx0` (no open DB transaction): monotonic deadline admission → strict JSON (S02) → transport
 *    parameter binding → schema → scope → tariff → permission → FLS write → confirmation gate → rate limit.
 * 2. `Tx1` (inside TenantSqlTransaction::run()): 1-RTT tenant CTE → epoch fence → idempotency fence
 *    (`pg_try_advisory_xact_lock`) → input hydration → `execute()` → idempotency receipt → COMMIT.
 * 3. `Tx0-post` (strictly after COMMIT): FLS read projection → channel projection → dirty-set signal.
 *
 * The instance holds no request state and is safe to share across requests.
 */
final readonly class OperationPipeline
{
    public const int MIN_RECEIVER_BUDGET_MS = 151;

    public const string HITL_CONFIRMATION_GATE = 'required_confirmation_gate';

    /** @var Closure(): ConnectionInterface */
    private Closure $connection;

    /**
     * @param  ConnectionInterface|(Closure(): ConnectionInterface)  $connection
     * @param  (Closure(ConnectionInterface, ScopeContext, Closure(): array{OperationResultEnvelope, bool}): array{OperationResultEnvelope, bool})|null  $withinTenantScope
     */
    public function __construct(
        private PipelineHooks $hooks,
        ConnectionInterface|Closure $connection,
        private StrictJsonLexicalGuard $jsonGuard = new StrictJsonLexicalGuard,
        private JcsCanonicalizer $jcs = new JcsCanonicalizer,
        private int $minReceiverBudgetMs = self::MIN_RECEIVER_BUDGET_MS,
        private ?LoggerInterface $logger = null,
        private FieldProjectionHook $fieldProjectionHook = new NullFieldProjectionHook,
        private ?Closure $withinTenantScope = null,
        private RuntimeTopology $topology = RuntimeTopology::Classic,
    ) {
        if ($this->minReceiverBudgetMs < self::MIN_RECEIVER_BUDGET_MS) {
            throw new InvalidArgumentException(sprintf(
                'OperationPipeline minReceiverBudgetMs must be >= %d.',
                self::MIN_RECEIVER_BUDGET_MS,
            ));
        }

        $this->connection = $connection instanceof Closure
            ? $connection
            : static fn (): ConnectionInterface => $connection;
    }

    #[\NoDiscard]
    public function execute(
        CompiledOperationSpec $spec,
        OperationRequestEnvelope $envelope,
        bool $nestedLocalHop = false,
        ?string $moduleRolePrefix = null,
    ): OperationResultEnvelope {
        $db = ($this->connection)();

        // ---------------------------------------------------------------- Tx0
        if (! $nestedLocalHop) {
            ExternalIoGuard::assertOutsideTransaction($db, 'operation_pipeline.tx0');
        }
        $remainingMs = $this->admitDeadline($envelope);

        $decoded = self::isBodylessRequest($spec, $envelope) && $envelope->rawJsonBody === ''
            ? []
            : $this->jsonGuard->decodeStrict($envelope->rawJsonBody);
        $input = $this->bindTransportParameters($spec, $envelope, $decoded);
        $this->hooks->schemaValidator($input, $spec->inputSchema);

        $idempotencyKey = $spec->mutation ? $envelope->idempotencyKey : null;
        if ($spec->mutation && $idempotencyKey === null && str_starts_with($spec->idempotencyPolicy, 'required_')) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'protocol.idempotency_key_required',
                detail: 'This operation requires an idempotency key.',
                httpStatusOverride: 400,
            );
        }

        $resolvedScope = $this->hooks->scopeResolver($envelope, $spec);
        $scope = $resolvedScope->withStatementTimeoutMs(self::statementBudgetMs($remainingMs, $spec));

        $this->hooks->tariffGate($scope, $spec);
        $this->hooks->permissionGate($scope, $spec, $input);
        $this->hooks->flsWriteGuard($scope, $spec, $input);
        if ($spec->hitlPolicy === self::HITL_CONFIRMATION_GATE) {
            $this->hooks->confirmationGate($scope, $spec, $input, $envelope->approvalTicket);
        }
        $this->hooks->rateLimiter($scope, $spec);

        // Gates may consume budget (remote policy reads); re-admit and re-bind the statement timeout.
        if (! $nestedLocalHop) {
            ExternalIoGuard::assertOutsideTransaction($db, 'operation_pipeline.tx0');
        }
        $remainingMs = $this->admitDeadline($envelope);
        $scope = $scope->withStatementTimeoutMs(self::statementBudgetMs($remainingMs, $spec));
        $context = $this->hooks->contextFactory($scope, $envelope, $spec);
        $this->fieldProjectionHook->assertInputWritable($spec, $input, $context);
        if (! $nestedLocalHop) {
            ExternalIoGuard::assertOutsideTransaction($db, 'operation_pipeline.tx0');
        }

        $digest = $idempotencyKey === null
            ? null
            : JcsDigest::ofCanonical($this->jcs->canonicalizeValue($input))->value;

        // ---------------------------------------------------------------- Tx1
        if ($spec->transactional) {
            $roleSql = $this->roleSwitchStatement($moduleRolePrefix);
            /** @var array{OperationResultEnvelope, bool} $outcome */
            $outcome = TenantSqlTransaction::run(
                $db,
                $scope,
                function (ConnectionInterface $tx, ScopeContext $txScope) use ($spec, $envelope, $input, $context, $idempotencyKey, $digest, $roleSql): array {
                    // In modular-box, SET LOCAL ROLE must run strictly FIRST inside Tx1 — never in Tx0.
                    if ($roleSql !== null) {
                        $tx->statement($roleSql);
                    }
                    $work = fn (): array => $this->runTransactional($tx, $txScope, $spec, $envelope, $input, $context, $idempotencyKey, $digest);

                    /** @var array{OperationResultEnvelope, bool} $scoped */
                    $scoped = $this->withinTenantScope === null ? $work() : ($this->withinTenantScope)($tx, $txScope, $work);

                    return $scoped;
                },
                readOnly: ! $spec->mutation,
            );
        } else {
            if ($idempotencyKey !== null) {
                throw new LogicException(sprintf(
                    'Operation "%s" accepts idempotency keys and therefore must be transactional.',
                    $spec->operationId,
                ));
            }
            $outcome = [
                new OperationResultEnvelope(
                    self::successStatus($spec, $envelope->channel),
                    $this->invokeHandler($spec, $input, $context),
                ),
                false,
            ];
        }
        [$result, $replayed] = $outcome;

        // ---------------------------------------------------------------- Tx0-post
        if (! $nestedLocalHop) {
            ExternalIoGuard::assertOutsideTransaction($db, 'operation_pipeline.tx0_post');
        }
        $projected = $this->hooks->flsReadProjector($scope, $spec, $result->payload);
        $isExportContext = $envelope->channel === OperationChannel::MCP
            || (is_array($spec->rest) && ($spec->rest['export'] ?? false) === true);
        $projected = $this->fieldProjectionHook->projectOutput($spec, $projected, $context, $isExportContext);
        $final = $this->projectChannel($spec, $envelope->channel, $result, $projected, $replayed);

        if ($spec->mutation && ! $replayed) {
            $this->signalDirtySet($scope, $spec);
        }

        return $final;
    }

    /**
     * Wraps a live OperationInvoker (DefaultOperationInvoker / IdempotentOperationInvoker)
     * in the shared 3-phase boundary (Tx0 -> Tx1 -> Tx0-post).
     *
     * In ModularBox topology, executes `SET LOCAL ROLE "<prefix>_runtime"` strictly first inside Tx1.
     */
    #[\NoDiscard]
    public function executeInvoker(
        OperationInvoker $invoker,
        OperationInvocation $invocation,
        ?ScopeContext $scope = null,
        bool $nestedLocalHop = false,
        ?string $moduleRolePrefix = null,
    ): OperationResult {
        $db = ($this->connection)();

        // Tx0
        if (! $nestedLocalHop) {
            ExternalIoGuard::assertOutsideTransaction($db, 'operation_pipeline.tx0');
        }

        // Tx1
        if ($scope !== null) {
            $roleSql = $this->roleSwitchStatement($moduleRolePrefix);
            /** @var OperationResult $result */
            $result = TenantSqlTransaction::run(
                $db,
                $scope,
                static function (ConnectionInterface $tx) use ($invoker, $invocation, $roleSql): OperationResult {
                    if ($roleSql !== null) {
                        $tx->statement($roleSql);
                    }

                    return $invoker->invoke($invocation);
                },
                readOnly: $invocation->operation->mode->value === 'query',
            );
        } else {
            $result = $invoker->invoke($invocation);
        }

        // Tx0-post
        if (! $nestedLocalHop) {
            ExternalIoGuard::assertOutsideTransaction($db, 'operation_pipeline.tx0_post');
        }

        return $result;
    }

    private function roleSwitchStatement(?string $moduleRolePrefix): ?string
    {
        if ($this->topology !== RuntimeTopology::ModularBox || $moduleRolePrefix === null) {
            return null;
        }

        if (preg_match('/\A[a-z][a-z0-9_]{0,48}\z/D', $moduleRolePrefix) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid modular-box role prefix "%s".', $moduleRolePrefix));
        }

        return sprintf('SET LOCAL ROLE "%s_runtime"', $moduleRolePrefix);
    }

    #[\NoDiscard]
    public static function deadlineExceeded(int $remainingMs): DomainProblem
    {
        return new DomainProblem(
            category: ProblemCategory::Timeout,
            errorCode: 'protocol.deadline_exceeded',
            detail: 'The request deadline budget is exhausted.',
            context: ['remaining_ms' => $remainingMs],
            retryable: true,
        );
    }

    #[\NoDiscard]
    public static function commandInProgress(): DomainProblem
    {
        return new DomainProblem(
            category: ProblemCategory::Conflict,
            errorCode: 'protocol.command_in_progress',
            detail: 'An operation with the same idempotency key is still in progress.',
            retryable: true,
            retryAfterSeconds: 1,
        );
    }

    #[\NoDiscard]
    public static function idempotencyPayloadMismatch(): DomainProblem
    {
        return new DomainProblem(
            category: ProblemCategory::Conflict,
            errorCode: 'protocol.idempotency_payload_mismatch',
            detail: 'The idempotency key was already used with a different payload.',
            retryable: false,
        );
    }

    /**
     * @param  array<array-key, mixed>  $input
     * @return array{OperationResultEnvelope, bool}
     */
    private function runTransactional(
        ConnectionInterface $tx,
        ScopeContext $txScope,
        CompiledOperationSpec $spec,
        OperationRequestEnvelope $envelope,
        array $input,
        object $context,
        ?string $idempotencyKey,
        ?string $digest,
    ): array {
        $this->hooks->epochFenceVerifier($tx, $txScope);

        if ($idempotencyKey !== null && $digest !== null) {
            $receipt = $this->hooks->idempotencyFence($tx, $txScope, $spec, $idempotencyKey, $digest);
            if ($receipt !== null) {
                return [$receipt->with(replayed: true), true];
            }
        }

        $result = new OperationResultEnvelope(
            self::successStatus($spec, $envelope->channel),
            $this->invokeHandler($spec, $input, $context),
        );

        if ($idempotencyKey !== null && $digest !== null) {
            $this->hooks->idempotencyStore($tx, $txScope, $spec, $idempotencyKey, $digest, $result);
        }

        return [$result, false];
    }

    /**
     * @param  array<array-key, mixed>  $input
     * @return array<array-key, mixed>
     */
    private function invokeHandler(CompiledOperationSpec $spec, array $input, object $context): array
    {
        $dto = $this->hooks->inputHydrator($spec->inputClass, $input);
        $handler = $this->hooks->handlerResolver($spec->handlerClass);
        if (! method_exists($handler, 'execute')) {
            throw new LogicException(sprintf('Operation handler "%s" must expose execute().', $handler::class));
        }

        $rawOutput = $handler->execute($dto, $context);

        return self::normalizeOutput($rawOutput);
    }

    private function admitDeadline(OperationRequestEnvelope $envelope): int
    {
        $nowNs = $this->hooks->monotonicClockNs();
        $remainingMs = intdiv($envelope->deadlineMonotonicNs - $nowNs, 1_000_000);

        if ($remainingMs <= 0
            || ($envelope->channel === OperationChannel::WIRE && $remainingMs < $this->minReceiverBudgetMs)) {
            throw self::deadlineExceeded(max(0, $remainingMs));
        }

        return $remainingMs;
    }

    private static function statementBudgetMs(int $remainingMs, CompiledOperationSpec $spec): int
    {
        return max(1, min($remainingMs, $spec->defaultTimeoutMs));
    }

    /**
     * Merges REST placeholders and query parameters into the decoded body.
     *
     * `$spec->rest['routeBindings']` / `$spec->rest['queryBindings']` (`placeholder => property`) carry the
     * compiled `FromRoute` / `FromQuery` metadata. Without route metadata placeholders bind by name; without
     * query metadata only top-level schema properties are bound. A body value contradicting a bound
     * transport value is rejected instead of silently overwritten.
     *
     * @param  array<array-key, mixed>  $decoded
     * @return array<array-key, mixed>
     */
    private function bindTransportParameters(CompiledOperationSpec $spec, OperationRequestEnvelope $envelope, array $decoded): array
    {
        if ($envelope->routeParams === [] && $envelope->queryParams === []) {
            return $decoded;
        }

        if ($decoded !== [] && array_is_list($decoded)) {
            throw self::bindingConflict('A JSON array body cannot be combined with route or query parameters.');
        }

        $merged = $decoded;
        $rest = $spec->rest ?? [];

        $routeBindings = self::bindingMap($rest['routeBindings'] ?? null, array_keys($envelope->routeParams));
        foreach ($routeBindings as $placeholder => $property) {
            if (array_key_exists($placeholder, $envelope->routeParams)) {
                $merged = self::bindValue($merged, $property, $envelope->routeParams[$placeholder]);
            }
        }

        $schemaProperties = is_array($spec->inputSchema['properties'] ?? null)
            ? array_map('strval', array_keys($spec->inputSchema['properties']))
            : array_keys($envelope->queryParams);
        $queryBindings = self::bindingMap($rest['queryBindings'] ?? null, $schemaProperties);
        foreach ($queryBindings as $parameter => $property) {
            if (array_key_exists($parameter, $envelope->queryParams)) {
                $merged = self::bindValue($merged, $property, $envelope->queryParams[$parameter]);
            }
        }

        return $merged;
    }

    /**
     * @param  list<array-key>  $defaultNames
     * @return array<string, string>
     */
    private static function bindingMap(mixed $declared, array $defaultNames): array
    {
        $map = [];
        if (is_array($declared)) {
            foreach ($declared as $source => $target) {
                if (is_string($source) && is_string($target) && $source !== '' && $target !== '') {
                    $map[$source] = $target;
                }
            }

            return $map;
        }

        foreach ($defaultNames as $name) {
            $map[(string) $name] = (string) $name;
        }

        return $map;
    }

    /**
     * @param  array<array-key, mixed>  $merged
     * @return array<array-key, mixed>
     */
    private static function bindValue(array $merged, string $property, mixed $value): array
    {
        if (array_key_exists($property, $merged)) {
            $existing = $merged[$property];
            $same = $existing === $value
                || (is_scalar($existing) && is_scalar($value) && (string) $existing === (string) $value);
            if (! $same) {
                throw self::bindingConflict(sprintf('Body field "%s" contradicts the bound transport parameter.', $property));
            }
        }

        $merged[$property] = $value;

        return $merged;
    }

    private static function bindingConflict(string $detail): DomainProblem
    {
        return new DomainProblem(
            category: ProblemCategory::Validation,
            errorCode: 'protocol.binding_conflict',
            detail: $detail,
            retryable: false,
            httpStatusOverride: 400,
        );
    }

    private static function isBodylessRequest(CompiledOperationSpec $spec, OperationRequestEnvelope $envelope): bool
    {
        if ($spec->mutation) {
            return false;
        }

        $method = match ($envelope->channel) {
            OperationChannel::REST => $spec->rest['method'] ?? null,
            OperationChannel::WIRE => $spec->wire['method'] ?? null,
            default => null,
        };

        return is_string($method) && in_array(strtoupper($method), ['GET', 'HEAD'], true);
    }

    private static function successStatus(CompiledOperationSpec $spec, OperationChannel $channel): int
    {
        if ($channel !== OperationChannel::REST) {
            return 200;
        }

        $status = $spec->rest['successStatus'] ?? 200;

        return is_int($status) && $status >= 200 && $status <= 299 ? $status : 200;
    }

    /**
     * @param  array<array-key, mixed>  $projected
     */
    private function projectChannel(
        CompiledOperationSpec $spec,
        OperationChannel $channel,
        OperationResultEnvelope $result,
        array $projected,
        bool $replayed,
    ): OperationResultEnvelope {
        $httpStatus = self::successStatus($spec, $channel);

        return match ($channel) {
            OperationChannel::MCP => new OperationResultEnvelope(
                httpStatus: $httpStatus,
                payload: $projected,
                headers: $result->headers,
                replayed: $replayed,
                mcpResult: [
                    'isError' => false,
                    'structuredContent' => $projected,
                    'content' => [[
                        'type' => 'text',
                        'text' => json_encode($projected, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                    ]],
                ],
            ),
            // WIRE: the envelope signature (incl. the replayed flag) is applied at the WireProtocol boundary.
            OperationChannel::REST, OperationChannel::WIRE, OperationChannel::IN_PROCESS => new OperationResultEnvelope(
                httpStatus: $httpStatus,
                payload: $projected,
                headers: $result->headers,
                replayed: $replayed,
            ),
        };
    }

    private function signalDirtySet(ScopeContext $scope, CompiledOperationSpec $spec): void
    {
        try {
            $this->hooks->dirtySetSignaler($scope, $spec);
        } catch (Throwable $failure) {
            // The transaction is already committed: a cache/Redis outage must neither roll back
            // nor turn the committed result into a 500. Reconciliation converges the dirty set.
            $this->logger?->warning('Post-commit dirty-set signal failed.', [
                'operation_id' => $spec->operationId,
                'exception_class' => $failure::class,
            ]);
        }
    }

    /** @return array<array-key, mixed> */
    private static function normalizeOutput(mixed $rawOutput): array
    {
        if (is_array($rawOutput)) {
            return $rawOutput;
        }

        if ($rawOutput === null) {
            return [];
        }

        if ($rawOutput instanceof JsonSerializable || is_object($rawOutput)) {
            $decoded = json_decode(
                json_encode($rawOutput, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
                true,
                512,
                JSON_THROW_ON_ERROR,
            );

            return is_array($decoded) ? $decoded : ['value' => $decoded];
        }

        return ['value' => $rawOutput];
    }
}
