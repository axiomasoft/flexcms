<?php

declare(strict_types=1);

namespace FlexCMS\Runtime\Http;

use FlexCMS\Kernel\Problem\DomainProblem;
use FlexCMS\Kernel\Problem\FieldViolation;
use FlexCMS\Wire\WireError;
use FlexCMS\Wire\WireOutcome;
use FlexCMS\Wire\WireProtocol;
use FlexCMS\Wire\WireRequest;
use Illuminate\Http\JsonResponse;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Single multi-channel projector of DomainProblem (ADR-N04, Bug #1):
 * RFC 9457 v2 REST documents (+ N−1 `legacy_error_code`), HMAC-signed Wire `not_applied`
 * rejections for 100% of 4xx/5xx and MCP `CallToolResult { isError: true }`.
 */
final readonly class ProblemProjector
{
    public const string CONTENT_TYPE = 'application/problem+json';

    private const int MAX_CONTEXT_STRING = 256;

    private const int MAX_CONTEXT_ENTRIES = 32;

    private const string SENSITIVE_KEY_PATTERN = '/(pass(word)?|secret|token|credential|authori[sz]ation|cookie|session|api[_-]?key|private|dsn|sql|query|stack|trace(?!_id)|email|phone|iban|card)/i';

    private const string SENSITIVE_VALUE_PATTERN = '/(SQLSTATE|password|secret|token|bearer\s|-----BEGIN|\bat\s+\S+\.php|\.php:\d+)/i';

    public function __construct(private ProblemProjectorConfig $config = new ProblemProjectorConfig) {}

    /**
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public function toRestPayload(DomainProblem $problem, string $traceId, ?string $instance = null): array
    {
        [$domain, $reason] = explode('.', $problem->errorCode, 2);

        $payload = [
            'type' => $this->config->errorUrnPrefix.$domain.':'.$reason,
            'title' => ucfirst(str_replace('_', ' ', $reason)),
            'status' => $problem->httpStatus(),
            'detail' => self::safeDetail($problem->getMessage(), $reason),
        ];
        if ($instance !== null && $instance !== '') {
            $payload['instance'] = $instance;
        }
        $payload['error_code'] = $problem->errorCode;

        $legacy = $problem->legacyV1Code();
        if ($this->config->emitLegacyV1Code && $legacy !== null && $legacy !== '') {
            $payload['legacy_error_code'] = $legacy;
        }

        $payload['trace_id'] = $traceId;
        $payload['retryable'] = $problem->isRetryable();
        if ($problem->retryAfterSeconds !== null) {
            $payload['retry_after_seconds'] = max(0, $problem->retryAfterSeconds);
        }

        if ($problem->violations !== []) {
            $payload['violations'] = array_map(
                static fn (FieldViolation $violation): array => [
                    'pointer' => $violation->pointer,
                    'code' => $violation->code,
                    'detail' => self::safeDetail($violation->detail, $violation->code),
                ],
                $problem->violations,
            );
        }

        $context = self::safeContext($problem->context);
        if ($context !== []) {
            $payload['context'] = $context;
        }

        if ($this->config->exposeDebugDetails && $problem->getPrevious() !== null) {
            // Class names only: messages, SQL and stack traces never leave the process.
            $payload['debug'] = ['previous_class' => $problem->getPrevious()::class];
        }

        return $payload;
    }

    #[\NoDiscard]
    public function toRestResponse(DomainProblem $problem, string $traceId, ?string $instance = null): Response
    {
        $payload = $this->toRestPayload($problem, $traceId, $instance);
        $headers = [
            'Content-Type' => self::CONTENT_TYPE,
            'Cache-Control' => 'no-store',
        ];
        if ($problem->retryAfterSeconds !== null) {
            $headers['Retry-After'] = (string) max(0, $problem->retryAfterSeconds);
        }

        return new JsonResponse(
            data: $payload,
            status: $problem->httpStatus(),
            headers: $headers,
            options: JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        );
    }

    /**
     * Signs a pre-handler `not_applied` rejection through WireProtocol::rejectRequest(): the caller can
     * authenticate the answer and never has to treat a 4xx/5xx as `WireOutcome::Unknown` (Bug #1).
     * `$request` must be the exact received WireRequest so `request_hash` binds method, path, headers, and raw body verbatim.
     *
     * @return array{status: int, headers: array<string, string|list<string>>, body: string, outcome: string, trace_id: string}
     */
    #[\NoDiscard]
    public function toSignedWireRejection(
        DomainProblem $problem,
        WireProtocol $wire,
        WireRequest $request,
        string $traceId,
    ): array {
        if (trim($request->method) === '' || trim($request->path) === '') {
            throw new InvalidArgumentException('WireRequest method and path must not be empty.');
        }

        $status = $problem->httpStatus();
        if ($status < 400 || $status > 599) {
            $status = 500;
        }

        [, $reason] = explode('.', $problem->errorCode, 2);
        $detail = self::safeDetail($problem->getMessage(), $reason);
        if (mb_strlen($detail, 'UTF-8') > 1000) {
            $detail = mb_substr($detail, 0, 1000, 'UTF-8');
        }
        $retryAfter = $problem->retryAfterSeconds === null ? null : min(86_400, max(0, $problem->retryAfterSeconds));

        $response = $wire->rejectRequest(
            $request,
            new WireError($problem->errorCode, $status, $detail, $problem->isRetryable(), $retryAfter),
        );

        return [
            'status' => $response->status,
            'headers' => $response->headers,
            'body' => $response->body,
            'outcome' => WireOutcome::NotApplied->value,
            'trace_id' => $traceId,
        ];
    }

    /**
     * @return array{isError: true, structuredContent: array<string, mixed>, content: list<array{type: string, text: string}>}
     */
    #[\NoDiscard]
    public function toMcpError(DomainProblem $problem, string $traceId): array
    {
        $structured = $this->toRestPayload($problem, $traceId);

        return [
            'isError' => true,
            'structuredContent' => $structured,
            'content' => [['type' => 'text', 'text' => is_string($structured['detail']) ? $structured['detail'] : '']],
        ];
    }

    private static function safeDetail(string $detail, string $fallbackReason): string
    {
        $clean = trim((string) preg_replace('/[\x00-\x1f\x7f]+/', ' ', $detail));
        if ($clean === '' || preg_match(self::SENSITIVE_VALUE_PATTERN, $clean) === 1) {
            return ucfirst(str_replace('_', ' ', $fallbackReason)).'.';
        }

        return $clean;
    }

    /**
     * Allowlist projection: scalar (or list of scalar) values under non-sensitive keys only.
     *
     * @param  array<array-key, mixed>  $context
     * @return array<string, scalar|null|list<scalar|null>>
     */
    private static function safeContext(array $context): array
    {
        $safe = [];
        foreach ($context as $key => $value) {
            if (count($safe) >= self::MAX_CONTEXT_ENTRIES) {
                break;
            }
            if (! is_string($key) || preg_match('/\A[a-z][a-z0-9_]{0,63}\z/', $key) !== 1
                || preg_match(self::SENSITIVE_KEY_PATTERN, $key) === 1) {
                continue;
            }

            if (is_array($value)) {
                if (! array_is_list($value)) {
                    continue;
                }
                $items = [];
                foreach ($value as $item) {
                    [$ok, $sanitized] = self::safeScalar($item);
                    if (! $ok) {
                        continue 2;
                    }
                    $items[] = $sanitized;
                }
                $safe[$key] = $items;

                continue;
            }

            [$ok, $sanitized] = self::safeScalar($value);
            if ($ok) {
                $safe[$key] = $sanitized;
            }
        }

        return $safe;
    }

    /**
     * @return array{bool, scalar|null} `[false, null]` when the value must be dropped
     */
    private static function safeScalar(mixed $value): array
    {
        if ($value === null || is_int($value) || is_bool($value)) {
            return [true, $value];
        }
        if (is_float($value)) {
            return is_finite($value) ? [true, $value] : [false, null];
        }
        if (! is_string($value)) {
            return [false, null];
        }

        $clean = (string) preg_replace('/[\x00-\x1f\x7f]+/', ' ', $value);
        if (preg_match(self::SENSITIVE_VALUE_PATTERN, $clean) === 1) {
            return [false, null];
        }

        return [true, mb_strlen($clean, 'UTF-8') > self::MAX_CONTEXT_STRING
            ? mb_substr($clean, 0, self::MAX_CONTEXT_STRING, 'UTF-8')
            : $clean];
    }
}
