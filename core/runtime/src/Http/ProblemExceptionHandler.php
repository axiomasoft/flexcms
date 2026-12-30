<?php

declare(strict_types=1);

namespace FlexCMS\Runtime\Http;

use Closure;
use FlexCMS\Kernel\Database\CrossModuleTransactionException;
use FlexCMS\Kernel\Database\DirectStateMutationException;
use FlexCMS\Kernel\Database\TenantBindingMismatchException;
use FlexCMS\Kernel\Database\TenantConnectionLostException;
use FlexCMS\Kernel\Database\TenantContextSwitchException;
use FlexCMS\Kernel\Database\UnsafeMigrationDownException;
use FlexCMS\Kernel\Json\DuplicateJsonKeyException;
use FlexCMS\Kernel\Problem\DomainProblem;
use FlexCMS\Kernel\Problem\FieldViolation;
use FlexCMS\Kernel\Problem\ProblemCategory;
use FlexCMS\Kernel\StateMachine\InvalidTransitionException;
use FlexCMS\Operations\Exceptions\BusInTransactionException;
use FlexCMS\Operations\Exceptions\TopologyRouteUnavailableException;
use FlexCMS\Outbox\Consumer\OutOfOrderDeliveryException;
use FlexCMS\Outbox\Consumer\WorkerLeaseLostException;
use FlexCMS\Outbox\DirtySet\RuntimePoisonedException;
use FlexCMS\Outbox\Intent\CustodyCasConflictException;
use FlexCMS\Outbox\Intent\CustodyDigestMismatchException;
use FlexCMS\Outbox\Intent\InvalidIntentTransitionException;
use FlexCMS\Outbox\Writer\OutboxEnvelopeMismatchException;
use FlexCMS\Outbox\Writer\OutboxIoInTransactionException;
use FlexCMS\Outbox\Writer\OutboxTransactionRequiredException;
use FlexCMS\Runtime\Enums\RuntimeTopology;
use FlexCMS\Runtime\Tenancy\RecoveryGenerationFence;
use FlexCMS\Wire\Client\WireTransportException;
use FlexCMS\Wire\Server\CommandInProgressException;
use FlexCMS\Wire\Server\PolicyEpochDriftException;
use FlexCMS\Wire\WireProtocol;
use FlexCMS\Wire\WireRequest;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tenant\Exceptions\Context\ContextDenied;
use Tenant\Exceptions\Context\ContextUnavailable;
use Tenant\Exceptions\Context\ScopeRequired;
use Tenant\Exceptions\Verification\BindingMismatch;
use Tenant\Exceptions\Verification\StaleIncarnation;
use Tenant\Exceptions\Verification\StaleRoute;
use Throwable;

/**
 * Converts every Throwable into a DomainProblem and renders it through ProblemProjector.
 *
 * Anything that is not already a DomainProblem becomes a canned problem: raw exception
 * messages, SQL, credentials and stack traces are never copied into the response.
 */
final readonly class ProblemExceptionHandler
{
    private const string TRACEPARENT_PATTERN = '/\A00-(?!0{32}-)([0-9a-f]{32})-(?!0{16}-)[0-9a-f]{16}-[0-9a-f]{2}\z/';

    public const string WIRE_EXECUTION_PHASE_ATTRIBUTE = 'flex_chassis.wire_execution_phase';

    public const string WIRE_PHASE_PRE_DISPATCH = 'pre_dispatch';

    public const string WIRE_PHASE_TX0 = 'tx0';

    public const string WIRE_PHASE_PRE_COMMIT = 'pre_commit';

    public const string WIRE_PHASE_TX1_ROLLED_BACK = 'tx1_rolled_back';

    public const string WIRE_PHASE_READ_ONLY = 'read_only';

    public const string WIRE_PHASE_TX0_POST = 'tx0_post';

    public const string WIRE_PHASE_POST_COMMIT = 'post_commit';

    /** @var array<string, true> */
    private const array UNCOMMITTED_WIRE_PHASES = [
        self::WIRE_PHASE_PRE_DISPATCH => true,
        self::WIRE_PHASE_TX0 => true,
        self::WIRE_PHASE_PRE_COMMIT => true,
        self::WIRE_PHASE_TX1_ROLLED_BACK => true,
        self::WIRE_PHASE_READ_ONLY => true,
    ];

    /**
     * @param  null|WireProtocol|(Closure(): ?WireProtocol)  $wire
     */
    public function __construct(
        private ProblemProjector $projector,
        private string $problemTypePrefix = 'urn:chassis:error:',
        private ?LoggerInterface $logger = null,
        private null|WireProtocol|Closure $wire = null,
    ) {}

    /**
     * Returns whether an exception for this request should render as RFC 9457 Problem JSON.
     * In Classic and ModularBox topologies, HTML Filament/Livewire/CMS routes remain HTML.
     */
    public static function shouldRenderAsProblem(?Request $request, RuntimeTopology $topology = RuntimeTopology::Distributed): bool
    {
        if ($topology->rendersAllRoutesAsProblem()) {
            return true;
        }
        if ($request === null) {
            return false;
        }

        $path = $request->getPathInfo();

        return $path === '/api'
            || str_starts_with($path, '/api/')
            || $path === '/internal/v1'
            || str_starts_with($path, '/internal/v1/')
            || $path === '/mcp'
            || str_starts_with($path, '/mcp/')
            || $request->expectsJson();
    }

    /**
     * Installs the handler as the HTTP renderer of a Laravel application.
     *
     * @param  Closure(): self  $resolve  Lazily resolves the shared handler from the container.
     */
    public static function register(
        Exceptions $exceptions,
        Closure $resolve,
        RuntimeTopology $topology = RuntimeTopology::Distributed,
    ): void {
        $exceptions->render(static function (Throwable $failure, Request $request) use ($resolve, $topology): ?Response {
            if (! self::shouldRenderAsProblem($request, $topology)) {
                return null;
            }

            return $resolve()->render($failure, $request);
        });
    }

    #[\NoDiscard]
    public function toProblem(Throwable $failure): DomainProblem
    {
        if ($failure instanceof DomainProblem) {
            return $failure;
        }

        $ring0 = self::mapRing0Exception($failure);
        if ($ring0 !== null) {
            return $ring0;
        }

        if ($failure instanceof ValidationException) {
            $violations = [];
            foreach ($failure->errors() as $field => $messages) {
                $pointer = '/'.str_replace(['~', '/', '.'], ['~0', '~1', '/'], (string) $field);
                foreach ((array) $messages as $message) {
                    $violations[] = new FieldViolation($pointer, 'invalid', is_string($message) ? $message : 'Invalid value.');
                }
            }

            return new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'protocol.validation_failed',
                detail: 'The request payload failed validation.',
                violations: $violations,
                retryable: false,
                previous: $failure,
            );
        }

        if ($failure instanceof AuthenticationException) {
            return self::fromHttpStatus(401, $failure);
        }

        if ($failure instanceof RecoveryGenerationFence) {
            return new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'tenancy.fenced_recovery_generation',
                detail: 'Tenant database recovery generation is fenced; retry after route refresh.',
                retryable: true,
                previous: $failure,
            );
        }

        if ($failure instanceof ContextDenied || $failure instanceof ScopeRequired) {
            return new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'tenancy.context_denied',
                detail: 'A valid tenant isolation context is required for this request.',
                retryable: false,
                previous: $failure,
            );
        }

        if ($failure instanceof BindingMismatch
            || $failure instanceof StaleIncarnation
            || $failure instanceof StaleRoute
            || $failure instanceof ContextUnavailable) {
            return new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'tenancy.binding_unavailable',
                detail: 'Tenant routing or database binding could not be verified.',
                retryable: true,
                previous: $failure,
            );
        }

        if ($failure instanceof HttpExceptionInterface) {
            return self::fromHttpStatus(
                $failure->getStatusCode(),
                $failure,
                self::extractRetryAfterSeconds($failure->getHeaders()),
            );
        }

        return new DomainProblem(
            category: ProblemCategory::Internal,
            errorCode: 'internal.unexpected_error',
            detail: 'An unexpected error occurred.',
            retryable: false,
            previous: $failure,
        );
    }

    private static function mapRing0Exception(Throwable $failure): ?DomainProblem
    {
        if ($failure instanceof BusInTransactionException) {
            return new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'bus_in_transaction',
                detail: 'Operation dispatch is forbidden inside an open database transaction.',
                context: ['route' => $failure->route, 'operation_id' => $failure->operationId],
                retryable: false,
                httpStatusOverride: 409,
                previous: $failure,
            );
        }

        if ($failure instanceof TopologyRouteUnavailableException) {
            return new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'topology_route_unavailable',
                detail: 'No topology route is configured for this operation.',
                context: ['operation_id' => $failure->operationId],
                retryable: false,
                httpStatusOverride: 503,
                previous: $failure,
            );
        }

        if ($failure instanceof WireTransportException) {
            $isTimeout = $failure->status === 504;

            return new DomainProblem(
                category: $isTimeout ? ProblemCategory::Timeout : ProblemCategory::Unavailable,
                errorCode: 'wire.transport_failure',
                detail: 'Wire transport request failed.',
                retryable: true,
                httpStatusOverride: $failure->status >= 400 && $failure->status <= 599 ? $failure->status : null,
                previous: $failure,
            );
        }

        $spec = match ($failure::class) {
            CrossModuleTransactionException::class => [ProblemCategory::Internal, 'chassis.cross_module_transaction', 'Cross-module port call inside an open transaction is forbidden.', false, null, null],
            DirectStateMutationException::class => [ProblemCategory::Internal, 'chassis.direct_state_mutation', 'Protected state column mutation outside StateMachine scope is forbidden.', false, null, null],
            TenantBindingMismatchException::class => [ProblemCategory::Authorization, 'chassis.tenant_binding_mismatch', 'Tenant database binding does not match the active scope.', false, null, null],
            TenantConnectionLostException::class => [ProblemCategory::Unavailable, 'chassis.tenant_connection_lost', 'Tenant database connection was lost during transaction execution.', true, null, null],
            TenantContextSwitchException::class => [ProblemCategory::Internal, 'chassis.tenant_context_switch', 'Tenant context switch inside an open transaction is forbidden.', false, null, null],
            UnsafeMigrationDownException::class => [ProblemCategory::Internal, 'chassis.unsafe_migration_down', 'Unsafe downward migration was blocked.', false, null, null],
            InvalidTransitionException::class => [ProblemCategory::Conflict, 'chassis.invalid_state_transition', 'Requested state transition is not permitted.', false, null, null],
            OutOfOrderDeliveryException::class => [ProblemCategory::Conflict, 'outbox.out_of_order_delivery', 'Event delivery arrived out of order and was deferred.', true, null, null],
            WorkerLeaseLostException::class => [ProblemCategory::Conflict, 'outbox.worker_lease_lost', 'Worker lease fencing token is stale or expired.', true, null, null],
            RuntimePoisonedException::class => [ProblemCategory::Unavailable, 'outbox.runtime_poisoned', 'Worker runtime state is poisoned and must recycle.', true, null, null],
            CustodyCasConflictException::class => [ProblemCategory::Conflict, 'outbox.custody_cas_conflict', 'Outbox custody compare-and-swap lost a concurrent race.', true, null, null],
            CustodyDigestMismatchException::class => [ProblemCategory::Conflict, 'outbox.custody_digest_mismatch', 'Idempotency key presented a divergent canonical payload digest.', false, null, null],
            InvalidIntentTransitionException::class => [ProblemCategory::Conflict, 'outbox.invalid_intent_transition', 'Requested custody intent state transition is invalid.', false, null, null],
            OutboxEnvelopeMismatchException::class => [ProblemCategory::Internal, 'outbox.envelope_mismatch', 'Outbox event envelope digest verification failed.', false, null, null],
            OutboxIoInTransactionException::class => [ProblemCategory::Internal, 'outbox.io_in_transaction', 'External I/O inside an open database transaction is forbidden.', false, null, null],
            OutboxTransactionRequiredException::class => [ProblemCategory::Internal, 'outbox.transaction_required', 'Transactional outbox write requires an active database transaction.', false, null, null],
            DuplicateJsonKeyException::class => [ProblemCategory::Validation, 'wire.duplicate_json_key', 'JSON object contains a duplicate member name.', false, 400, null],
            CommandInProgressException::class => [ProblemCategory::Conflict, 'wire.command_in_progress', 'A command with this idempotency key is in progress.', true, 409, 1],
            PolicyEpochDriftException::class => [ProblemCategory::PreconditionFailed, 'wire.policy_epoch_drift', 'The Wire authorization fence changed.', false, 412, null],
            default => null,
        };

        if ($spec === null) {
            return null;
        }

        [$category, $code, $detail, $retryable, $statusOverride, $retryAfter] = $spec;

        return new DomainProblem(
            category: $category,
            errorCode: $code,
            detail: $detail,
            retryable: $retryable,
            httpStatusOverride: $statusOverride !== null && $statusOverride !== $category->defaultHttpStatus() ? $statusOverride : null,
            retryAfterSeconds: $retryAfter,
            previous: $failure,
        );
    }

    /**
     * Records the current Wire execution phase on the HTTP request so exception rendering
     * only signs `not_applied` when no mutation could have committed.
     */
    public static function setWireExecutionPhase(Request $request, string $phase): void
    {
        $request->attributes->set(self::WIRE_EXECUTION_PHASE_ATTRIBUTE, $phase);
    }

    #[\NoDiscard]
    public function render(Throwable $failure, ?Request $request = null): Response
    {
        if ($failure instanceof HttpResponseException) {
            return $failure->getResponse();
        }

        $isWire = self::isWireRequest($request);
        $isMcp = ! $isWire && self::isMcpRequest($request);

        if (! $isWire && ! $isMcp) {
            $tenancy = ContextRequestBoundaryMiddleware::renderTenancyFailure($failure, $request, $this->problemTypePrefix);
            if ($tenancy !== null) {
                return $tenancy;
            }
        }

        $problem = $this->toProblem($failure);
        if ($problem->httpStatus() >= 500) {
            $this->logger?->error('Unhandled request failure rendered as problem document.', [
                'error_code' => $problem->errorCode,
                'exception_class' => $failure::class,
            ]);
        }

        $traceId = self::traceId($request);
        if ($isWire && $request !== null && self::isUncommittedWirePhase($request)) {
            $wire = $this->resolveWireProtocol();
            if ($wire === null) {
                throw new RuntimeException('WireProtocol is required to project Wire error responses.');
            }
            $signed = $this->projector->toSignedWireRejection(
                $problem,
                $wire,
                new WireRequest($request->method(), $request->getPathInfo(), self::wireHeaders($request), $request->getContent()),
                $traceId,
            );
            $response = new Response($signed['body'], $signed['status'], $signed['headers']);
        } elseif ($isMcp) {
            $headers = ['Cache-Control' => 'no-store'];
            if ($problem->retryAfterSeconds !== null) {
                $headers['Retry-After'] = (string) max(0, $problem->retryAfterSeconds);
            }
            $response = new JsonResponse(
                data: $this->projector->toMcpError($problem, $traceId),
                status: $problem->httpStatus(),
                headers: $headers,
                options: JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
            );
        } else {
            $response = $this->projector->toRestResponse($problem, $traceId, $request?->getPathInfo());
        }

        if ($failure instanceof HttpExceptionInterface) {
            self::applyHttpExceptionHeaders($response, $failure);
        }

        return $response;
    }

    private static function fromHttpStatus(int $status, Throwable $previous, ?int $retryAfterSeconds = null): DomainProblem
    {
        [$category, $code, $detail] = match (true) {
            $status === 400 => [ProblemCategory::Validation, 'protocol.bad_request', 'The request is malformed.'],
            $status === 401 => [ProblemCategory::Authentication, 'auth.unauthenticated', 'Authentication is required.'],
            $status === 403 => [ProblemCategory::Authorization, 'auth.forbidden', 'The action is not permitted.'],
            $status === 404 => [ProblemCategory::NotFound, 'http.resource_not_found', 'The requested resource was not found.'],
            $status === 405 => [ProblemCategory::Validation, 'http.method_not_allowed', 'The HTTP method is not allowed.'],
            $status === 409 => [ProblemCategory::Conflict, 'http.conflict', 'The request conflicts with the current state.'],
            $status === 412 => [ProblemCategory::PreconditionFailed, 'http.precondition_failed', 'A request precondition failed.'],
            $status === 413 => [ProblemCategory::Validation, 'protocol.payload_too_large', 'The request payload is too large.'],
            $status === 415 => [ProblemCategory::Validation, 'protocol.unsupported_media_type', 'The media type is not supported.'],
            $status === 422 => [ProblemCategory::Validation, 'protocol.unprocessable', 'The request could not be processed.'],
            $status === 429 => [ProblemCategory::RateLimited, 'http.rate_limited', 'Too many requests.'],
            $status === 502 => [ProblemCategory::Unavailable, 'http.bad_gateway', 'An upstream service returned an invalid response.'],
            $status === 503 => [ProblemCategory::Unavailable, 'http.unavailable', 'The service is temporarily unavailable.'],
            $status === 504 => [ProblemCategory::Timeout, 'http.gateway_timeout', 'The upstream request timed out.'],
            $status >= 400 && $status < 500 => [ProblemCategory::Validation, 'http.client_error', 'The request was rejected.'],
            default => [ProblemCategory::Internal, 'internal.unexpected_error', 'An unexpected error occurred.'],
        };
        $override = $status >= 400 && $status <= 599 && $status !== $category->defaultHttpStatus() ? $status : null;

        return new DomainProblem(
            category: $category,
            errorCode: $code,
            detail: $detail,
            httpStatusOverride: $override,
            retryAfterSeconds: $retryAfterSeconds,
            previous: $previous,
        );
    }

    private function resolveWireProtocol(): ?WireProtocol
    {
        return $this->wire instanceof Closure ? ($this->wire)() : $this->wire;
    }

    private static function isUncommittedWirePhase(Request $request): bool
    {
        $phase = $request->attributes->get(self::WIRE_EXECUTION_PHASE_ATTRIBUTE);
        if (! is_string($phase)) {
            return false;
        }

        return isset(self::UNCOMMITTED_WIRE_PHASES[strtolower(trim($phase))]);
    }

    private static function isWireRequest(?Request $request): bool
    {
        if ($request === null) {
            return false;
        }
        $path = $request->getPathInfo();

        return $path === '/internal/v1' || str_starts_with($path, '/internal/v1/');
    }

    private static function isMcpRequest(?Request $request): bool
    {
        if ($request === null) {
            return false;
        }
        $path = $request->getPathInfo();

        return $path === '/mcp' || str_starts_with($path, '/mcp/');
    }

    /**
     * @return array<string, list<string>>
     */
    private static function wireHeaders(Request $request): array
    {
        /** @var array<string, list<string>> $normalized */
        $normalized = [];
        foreach ($request->headers->all() as $name => $values) {
            $items = array_values(array_filter(
                $values,
                static fn (?string $item): bool => $item !== null,
            ));
            if ($items !== []) {
                $normalized[(string) $name] = $items;
            }
        }

        return $normalized;
    }

    /**
     * @param  array<array-key, mixed>  $headers
     */
    private static function extractRetryAfterSeconds(array $headers): ?int
    {
        foreach ($headers as $name => $value) {
            if (! is_string($name) || strcasecmp($name, 'Retry-After') !== 0) {
                continue;
            }
            $scalar = is_array($value) ? ($value[0] ?? null) : $value;
            if (is_int($scalar) && $scalar >= 0) {
                return $scalar;
            }
            if (is_string($scalar) && preg_match('/\A(?:0|[1-9][0-9]*)\z/', trim($scalar)) === 1) {
                return (int) trim($scalar);
            }
        }

        return null;
    }

    private static function applyHttpExceptionHeaders(Response $response, HttpExceptionInterface $failure): void
    {
        foreach ($failure->getHeaders() as $name => $value) {
            if (! is_string($name) || $name === '') {
                continue;
            }
            $lower = strtolower($name);
            if ($lower === 'content-type' || $lower === 'cache-control' || $lower === 'set-cookie'
                || $response->headers->has($name)) {
                continue;
            }
            if (is_array($value)) {
                $values = array_values(array_filter(
                    array_map(static fn (mixed $item): string => is_scalar($item) ? (string) $item : '', $value),
                    static fn (string $item): bool => $item !== '',
                ));
                if ($values !== []) {
                    $response->headers->set($name, $values);
                }
            } elseif (is_scalar($value) && (string) $value !== '') {
                $response->headers->set($name, (string) $value);
            }
        }
    }

    private static function traceId(?Request $request): string
    {
        $traceparent = $request?->headers->get('Traceparent');
        if (is_string($traceparent) && preg_match(self::TRACEPARENT_PATTERN, $traceparent, $match) === 1) {
            return $match[1];
        }

        return bin2hex(random_bytes(16));
    }
}
