<?php

declare(strict_types=1);

namespace FlexCMS\Wire;

use Closure;
use FlexCMS\Kernel\Identifiers\UuidV7;
use FlexCMS\Kernel\Json\DuplicateJsonKeyException;
use FlexCMS\Kernel\Json\JcsCanonicalizer;
use FlexCMS\Kernel\Json\JcsDigest;
use FlexCMS\Kernel\Json\JsonObject as ParsedJsonObject;
use FlexCMS\Kernel\Json\StreamingJsonLexer;
use FlexCMS\Wire\Client\WireDeadlineBudget;
use FlexCMS\Wire\Client\WireReceipt;
use FlexCMS\Wire\Server\WireCall;
use FlexCMS\Wire\Signing\KeyRingInterface;
use FlexCMS\Wire\Signing\NonceReplayStoreInterface;
use FlexCMS\Wire\Signing\WireContext;
use FlexCMS\Wire\Signing\WireContextHeader;
use FlexCMS\Wire\Signing\WireHeaderConfig;
use FlexCMS\Wire\Signing\WireSignatureVerifier;
use FlexCMS\Wire\Signing\WireSigner;
use HashContext;
use InvalidArgumentException;
use JsonException;
use stdClass;

final readonly class WireProtocol
{
    private const int MAX_REJECTION_BODY_BYTES = 4_194_304;

    /**
     * json_decode($json, false, 512) accepts 511 nested containers and rejects a 512th.
     * Object keys that start with NUL are reserved for PHP property mangling.
     */
    private const int PHP_JSON_MAX_CONTAINERS = 511;

    private JcsCanonicalizer $jcs;

    private WireContextHeader $contextHeader;

    private WireSigner $signer;

    private WireSignatureVerifier $verifier;

    /** @var Closure(): int */
    private Closure $unixMs;

    /** @var Closure(): int */
    private Closure $nowNs;

    /**
     * @param  (Closure(): int)|null  $unixMs
     * @param  (Closure(): int)|null  $nowNs
     */
    public function __construct(
        public WireHeaderConfig $headers,
        KeyRingInterface $keys,
        ?Closure $unixMs = null,
        ?Closure $nowNs = null,
        private ?NonceReplayStoreInterface $nonceStore = null,
        private bool $requireReadReplayProtection = true,
    ) {
        $this->jcs = new JcsCanonicalizer;
        $this->contextHeader = new WireContextHeader($headers, $this->jcs);
        $this->signer = new WireSigner($keys);
        $this->verifier = new WireSignatureVerifier($keys);
        $this->unixMs = $unixMs ?? static fn (): int => (int) floor(microtime(true) * 1000);
        $this->nowNs = $nowNs ?? static fn (): int => (int) hrtime(true);
    }

    /** @param int|Closure(): int $deadlineMs */
    public function request(
        WireOperation $operation,
        WireContext $context,
        string $operationId,
        ?string $idempotencyKey,
        string $json,
        int|Closure $deadlineMs,
        string $traceparent,
        ?WireCall $parent = null,
    ): WireRequest {
        $context = WireContext::fromClaims(array_replace($context->claims($this->headers), [
            'issued_at_unix_ms' => ($this->unixMs)(),
            'nonce' => bin2hex(random_bytes(16)),
            'hop_count' => $parent === null ? $context->hopCount : $parent->context->hopCount + 1,
        ]), $this->headers, $operation->accountLevel);
        if ($context->issuerCell !== $this->headers->localCell) {
            throw new InvalidArgumentException('Wire issuer must match the configured local cell.');
        }

        $this->validateIdentity($operation, $operationId, $idempotencyKey, $traceparent);

        $bodyless = in_array($operation->method, ['GET', 'HEAD'], true);
        if ($bodyless) {
            if ($json !== '' && $json !== '{}') {
                throw new InvalidArgumentException('GET/HEAD Wire operations require an empty payload.');
            }
            $digest = JcsDigest::ofCanonical('{}');
            $wireBody = '';
        } else {
            [$canonical, $digest] = $this->inspectPayload($json);
            $wireBody = $canonical;
        }

        $rawContext = $this->contextHeader->encode($context);
        $deadlineMs = $deadlineMs instanceof Closure ? $deadlineMs() : $deadlineMs;
        self::parseDeadline((string) $deadlineMs);

        $signature = $this->signer->sign($context->issuerCell, self::requestSigningString(
            $operation, $rawContext, $idempotencyKey, $digest, $deadlineMs,
        ));
        // The route binds the operation name. The operation ID is receipt correlation metadata.
        $headers = [
            $this->headers->context() => $rawContext,
            $this->headers->signature() => $signature,
            $this->headers->operationId() => $operationId,
            $this->headers->deadline() => (string) $deadlineMs,
            $this->headers->digest() => $digest->value,
            'Traceparent' => $traceparent,
        ];
        if (! $bodyless) {
            $headers['Content-Type'] = 'application/json';
        }
        if ($idempotencyKey !== null) {
            $headers[$this->headers->idempotencyKey()] = $idempotencyKey;
        }

        return new WireRequest($operation->method, $operation->path, $headers, $wireBody);
    }

    public function verifyRequest(WireRequest $request, WireOperation $operation): WireCall
    {
        $startedAt = ($this->nowNs)();
        if ($request->method !== $operation->method || $request->path !== $operation->path) {
            throw new WireError('invalid_route', 400, 'Wire request does not match the registered operation.');
        }

        $signature = $request->header($this->headers->signature()) ?? '';
        if ($signature === '') {
            throw new WireError('invalid_signature', 401, 'Missing Wire signature.');
        }
        $rawContext = $request->header($this->headers->context()) ?? '';
        $context = $this->contextHeader->decode($rawContext, $operation->accountLevel);
        $deadlineMs = self::parseDeadline($request->header($this->headers->deadline()));
        $operationId = $request->header($this->headers->operationId()) ?? '';
        $idempotencyKey = $this->extractIdempotencyKey($request);
        $traceparent = $request->header('Traceparent') ?? '';
        $this->validateIdentity($operation, $operationId, $idempotencyKey, $traceparent);

        try {
            $claimedDigest = new JcsDigest($request->header($this->headers->digest()) ?? '');
        } catch (InvalidArgumentException) {
            throw new WireError('invalid_digest', 400, 'Invalid or missing Wire content digest.');
        }
        $this->verifier->verify($context->issuerCell, $signature, self::requestSigningString(
            $operation, $rawContext, $idempotencyKey, $claimedDigest, $deadlineMs,
        ));
        WireDeadlineBudget::admitInbound($deadlineMs);

        if (in_array($operation->method, ['GET', 'HEAD'], true)) {
            if ($request->body !== '') {
                throw new WireError('invalid_json', 400, 'GET/HEAD Wire requests cannot contain an HTTP body.');
            }
            $canonical = '{}';
            $digest = JcsDigest::ofCanonical('{}');
        } else {
            [$canonical, $digest] = $this->inspectPayload($request->body);
        }
        if (! $claimedDigest->equals($digest)) {
            throw new WireError('content_digest_mismatch', 400, 'Wire payload does not match its signed digest.');
        }

        $this->verifier->verifyContext(
            $context,
            $this->headers->localCell,
            ($this->unixMs)(),
            $this->nonceStore,
            enforceNonceReplay: ! $operation->mutation && $this->requireReadReplayProtection,
        );

        return new WireCall(
            $operation,
            $operationId,
            $idempotencyKey,
            $context,
            $digest,
            $deadlineMs,
            WireDeadlineBudget::start($deadlineMs, $this->nowNs, $startedAt),
            $traceparent,
            $signature,
            $canonical,
        );
    }

    /**
     * Signs a deterministic pre-handler WireOutcome::NotApplied rejection bound to the exact
     * raw received headers and body bytes via `request_hash` (`v1-response`).
     */
    public function rejectRequest(WireRequest $request, WireError $error, ?int $remainingMs = null): WireResponse
    {
        try {
            $traceparent = $request->header('Traceparent');
        } catch (WireError) {
            $traceparent = null;
        }

        $result = $this->failure($error, $traceparent, WireOutcome::NotApplied);
        $retryAfter = $result->problem->retry_after ?? null;
        $requestHash = $this->rejectionRequestHash($request);
        $requestSignature = $this->safeRequestSignature($request);

        if (strtoupper($request->method) === 'HEAD') {
            $fields = [
                'envelope_kind' => 'head_request_rejection',
                'request_hash' => $requestHash,
                'outcome' => WireOutcome::NotApplied->value,
                'retry_after' => $retryAfter,
            ];
            $signature = $this->signer->sign(
                $this->headers->localCell,
                $this->responseSigningString($requestSignature, $result->status, $fields),
            );

            return new WireResponse(
                $result->status,
                $this->responseHeaders($signature, false, is_int($retryAfter) ? $retryAfter : null),
                '',
            );
        }

        $fields = [
            'envelope_kind' => 'request_rejection',
            'request_hash' => $requestHash,
            'outcome' => WireOutcome::NotApplied->value,
            'problem' => $result->problem,
        ];

        $signature = $this->signer->sign(
            $this->headers->localCell,
            $this->responseSigningString($requestSignature, $result->status, $fields),
        );
        $envelope = $fields + ['signature_hmac_sha256' => $signature];

        return new WireResponse(
            $result->status,
            $this->responseHeaders($signature, false, is_int($retryAfter) ? $retryAfter : null),
            json_encode($envelope, JSON_THROW_ON_ERROR),
        );
    }

    public function response(WireCall $call, WireResult $result): WireResponse
    {
        $retryAfter = $result->problem->retry_after ?? null;
        $retryAfterInt = is_int($retryAfter) ? $retryAfter : null;

        if (strtoupper($call->operation->method) === 'HEAD') {
            $headEnvelope = [
                'envelope_kind' => 'head_response',
                'operation_id' => $call->operationId,
                'input_hash' => $call->inputHash->value,
                'traceparent' => $call->traceparent,
                'outcome' => $result->outcome->value,
                'replayed' => $result->replayed,
                'retry_after' => $retryAfterInt,
            ];
            $signature = $this->signer->sign(
                $this->headers->localCell,
                $this->responseSigningString($call->signatureHmacSha256, $result->status, $headEnvelope),
            );

            return new WireResponse(
                $result->status,
                $this->responseHeaders($signature, $result->replayed, $retryAfterInt),
                '',
            );
        }

        $envelope = [
            'envelope_kind' => 'response',
            'operation_id' => $call->operationId,
            'input_hash' => $call->inputHash->value,
            'deadline_remaining_ms' => $call->deadline->remainingMs(),
            'traceparent' => $call->traceparent,
            'outcome' => $result->outcome->value,
            'replayed' => $result->replayed,
            'revision' => $result->revision,
            'data' => $result->data,
            'problem' => $result->problem,
        ];
        $signature = $this->signer->sign($this->headers->localCell, $this->responseSigningString(
            $call->signatureHmacSha256, $result->status, $envelope,
        ));
        $envelope['signature_hmac_sha256'] = $signature;

        return new WireResponse(
            $result->status,
            $this->responseHeaders($signature, $result->replayed, $retryAfterInt),
            json_encode($envelope, JSON_THROW_ON_ERROR),
        );
    }

    public function verifyResponse(WireRequest $request, string $remoteCell, WireResponse $response): WireReceipt
    {
        try {
            if (strtoupper($request->method) === 'HEAD' && $response->body === '') {
                return $this->verifyHeadResponse($request, $remoteCell, $response);
            }

            $parsed = StreamingJsonLexer::scan($response->body, true);
            if (! $parsed instanceof ParsedJsonObject) {
                throw new InvalidArgumentException('Missing signed response envelope.');
            }
            self::assertPhpRepresentable($parsed, 1);
            $envelope = self::toStdClass($parsed);
            if (! $envelope instanceof stdClass || ! is_string($envelope->signature_hmac_sha256 ?? null)) {
                throw new InvalidArgumentException('Missing signed response envelope.');
            }

            $responseSignature = $envelope->signature_hmac_sha256;
            $headerSignature = self::extractResponseHeader($response, $this->headers->signature());
            if ($headerSignature !== null && ! hash_equals($headerSignature, $responseSignature)) {
                throw new InvalidArgumentException('Mismatched Wire response signature header.');
            }

            /** @var array<string, mixed> $signedFields */
            $signedFields = get_object_vars($envelope);
            unset($signedFields['signature_hmac_sha256']);

            if (($envelope->envelope_kind ?? null) === 'request_rejection') {
                return $this->verifyRequestRejection($request, $remoteCell, $response, $responseSignature, $signedFields, $envelope);
            }

            $signature = $request->header($this->headers->signature()) ?? '';
            $operationId = $request->header($this->headers->operationId()) ?? '';
            $trace = $request->header('Traceparent');
            $hash = new JcsDigest($request->header($this->headers->digest()) ?? '');

            $this->verifier->verify($remoteCell, $responseSignature, $this->responseSigningString(
                $signature, $response->status, $signedFields,
            ));

            $supportedFields = [
                'envelope_kind', 'operation_id', 'input_hash', 'deadline_remaining_ms', 'traceparent',
                'outcome', 'replayed', 'revision', 'context', 'data', 'problem',
            ];
            if (array_diff(array_keys($signedFields), $supportedFields) !== []) {
                throw new InvalidArgumentException('Unexpected Wire response field.');
            }
            if (array_key_exists('context', $signedFields)) {
                $this->verifyResponseContext($signedFields['context'], $remoteCell);
            }

            $outcome = is_string($envelope->outcome ?? null) ? WireOutcome::tryFrom($envelope->outcome) : null;
            $remaining = $envelope->deadline_remaining_ms ?? null;
            $data = $envelope->data ?? null;
            $problem = $envelope->problem ?? null;
            $revision = $envelope->revision ?? null;
            if (($envelope->envelope_kind ?? null) !== 'response'
                || ($envelope->operation_id ?? null) !== $operationId
                || ($envelope->traceparent ?? null) !== $trace
                || ($envelope->input_hash ?? null) !== $hash->value
                || ! is_int($remaining) || $remaining < 0 || $remaining > WireDeadlineBudget::MAX_MS
                || ! is_bool($envelope->replayed ?? null) || $outcome === null
                || ($revision !== null && ! is_int($revision))
                || ($data !== null && ! $data instanceof stdClass)
                || ($problem !== null && ! $problem instanceof stdClass)
            ) {
                throw new InvalidArgumentException('Invalid signed response envelope.');
            }

            return new WireReceipt($operationId, $hash, new WireResult(
                $response->status, $outcome, $envelope->replayed, $data, $problem, $revision,
            ));
        } catch (JsonException|InvalidArgumentException|WireError) {
            return $this->unknown(
                $request,
                new WireError('response_signature_invalid', 502, 'The Wire response could not be authenticated.', true),
            );
        }
    }

    public function unknown(WireRequest $request, WireError $error): WireReceipt
    {
        [$operationId, $digest, $traceparent] = $this->safeReceiptCorrelation($request);

        return new WireReceipt(
            $operationId,
            $digest,
            $this->failure($error, $traceparent, WireOutcome::Unknown),
        );
    }

    public function failure(WireError $error, ?string $traceparent, WireOutcome $outcome = WireOutcome::NotApplied): WireResult
    {
        $code = str_replace('.', '_', $error->errorCode);
        $problem = (object) [
            'type' => 'urn:'.strtolower($this->headers->prefix).':error:'.$code,
            'title' => ucfirst(str_replace('_', ' ', $code)),
            'status' => $error->status,
            'detail' => $error->getMessage(),
            'error_code' => $code,
            'retryable' => $error->retryable,
            'trace_id' => $traceparent !== null && self::validTraceparent($traceparent)
                ? substr($traceparent, 3, 32) : bin2hex(random_bytes(16)),
        ];
        if ($error->retryAfter !== null) {
            $problem->retry_after = $error->retryAfter;
        }

        return new WireResult($error->status, $outcome, problem: $problem);
    }

    public function badRequest(WireError $error): WireResponse
    {
        return new WireResponse($error->status, [
            'Content-Type' => 'application/problem+json',
            'Cache-Control' => 'no-store',
        ], json_encode($this->failure($error, null)->problem, JSON_THROW_ON_ERROR));
    }

    private function verifyHeadResponse(WireRequest $request, string $remoteCell, WireResponse $response): WireReceipt
    {
        $headerSignature = self::extractResponseHeader($response, $this->headers->signature());
        if ($headerSignature === null || $headerSignature === '') {
            throw new InvalidArgumentException('Missing signed HEAD response signature.');
        }

        $replayedHeader = self::extractResponseHeader($response, $this->headers->replayed());
        $replayed = match ($replayedHeader) {
            null, 'false' => false,
            'true' => true,
            default => throw new InvalidArgumentException('Invalid Wire replayed header.'),
        };

        $retryAfterHeader = self::extractResponseHeader($response, 'Retry-After');
        if ($retryAfterHeader === null) {
            $retryAfter = null;
        } elseif (preg_match('/\A(?:0|[1-9][0-9]*)\z/', $retryAfterHeader) === 1 && (int) $retryAfterHeader <= 86_400) {
            $retryAfter = (int) $retryAfterHeader;
        } else {
            throw new InvalidArgumentException('Invalid Retry-After header.');
        }

        if (in_array($response->status, [200, 202], true)) {
            if ($retryAfter !== null) {
                throw new InvalidArgumentException('Unexpected Retry-After header on applied HEAD response.');
            }
            $signature = $request->header($this->headers->signature()) ?? '';
            $operationId = $request->header($this->headers->operationId()) ?? '';
            $trace = $request->header('Traceparent');
            $hash = new JcsDigest($request->header($this->headers->digest()) ?? '');

            $headEnvelope = [
                'envelope_kind' => 'head_response',
                'operation_id' => $operationId,
                'input_hash' => $hash->value,
                'traceparent' => $trace,
                'outcome' => WireOutcome::Applied->value,
                'replayed' => $replayed,
                'retry_after' => null,
            ];
            $this->verifier->verify(
                $remoteCell,
                $headerSignature,
                $this->responseSigningString($signature, $response->status, $headEnvelope),
            );

            return new WireReceipt($operationId, $hash, new WireResult($response->status, WireOutcome::Applied, $replayed));
        }

        if ($response->status < 400 || $response->status > 599 || $replayed) {
            throw new InvalidArgumentException('Invalid HEAD Wire error response.');
        }

        $verified = false;
        try {
            $signature = $request->header($this->headers->signature()) ?? '';
            $operationId = $request->header($this->headers->operationId()) ?? '';
            $trace = $request->header('Traceparent');
            $hash = new JcsDigest($request->header($this->headers->digest()) ?? '');
            $headEnvelope = [
                'envelope_kind' => 'head_response',
                'operation_id' => $operationId,
                'input_hash' => $hash->value,
                'traceparent' => $trace,
                'outcome' => WireOutcome::NotApplied->value,
                'replayed' => false,
                'retry_after' => $retryAfter,
            ];
            $this->verifier->verify(
                $remoteCell,
                $headerSignature,
                $this->responseSigningString($signature, $response->status, $headEnvelope),
            );
            $verified = true;
        } catch (InvalidArgumentException|WireError) {
            $verified = false;
        }

        if (! $verified) {
            $headRejection = [
                'envelope_kind' => 'head_request_rejection',
                'request_hash' => $this->rejectionRequestHash($request),
                'outcome' => WireOutcome::NotApplied->value,
                'retry_after' => $retryAfter,
            ];
            $this->verifier->verify(
                $remoteCell,
                $headerSignature,
                $this->responseSigningString($this->safeRequestSignature($request), $response->status, $headRejection),
            );
        }

        [$operationId, $digest, $traceparent] = $this->safeReceiptCorrelation($request);
        $retryable = $retryAfter !== null || $response->status === 429 || $response->status >= 500;
        $problem = $this->failure(
            new WireError('http_'.$response->status, $response->status, 'Signed HEAD Wire error response.', $retryable, $retryAfter),
            $traceparent,
            WireOutcome::NotApplied,
        )->problem;

        return new WireReceipt($operationId, $digest, new WireResult(
            $response->status,
            WireOutcome::NotApplied,
            problem: $problem,
        ));
    }

    /**
     * @param  array<string, mixed>  $signedFields
     */
    private function verifyRequestRejection(
        WireRequest $request,
        string $remoteCell,
        WireResponse $response,
        string $responseSignature,
        array $signedFields,
        stdClass $envelope,
    ): WireReceipt {
        $expectedKeys = ['envelope_kind', 'request_hash', 'outcome', 'problem'];
        if (count($signedFields) !== 4 || array_diff(array_keys($signedFields), $expectedKeys) !== []) {
            throw new InvalidArgumentException('Unexpected Wire request_rejection field.');
        }

        $this->verifier->verify(
            $remoteCell,
            $responseSignature,
            $this->responseSigningString($this->safeRequestSignature($request), $response->status, $signedFields),
        );

        $requestHash = $envelope->request_hash ?? null;
        if (! is_string($requestHash) || preg_match('/\A[0-9a-f]{64}\z/', $requestHash) !== 1) {
            throw new InvalidArgumentException('Invalid Wire request_rejection hash.');
        }
        if (! hash_equals($this->rejectionRequestHash($request), $requestHash)) {
            throw new InvalidArgumentException('Wire request_rejection hash does not match the sent request.');
        }

        $problem = $envelope->problem ?? null;
        if (
            ($envelope->outcome ?? null) !== WireOutcome::NotApplied->value
            || ! $problem instanceof stdClass
            || ($problem->status ?? null) !== $response->status
            || ! is_string($problem->error_code ?? null) || $problem->error_code === ''
            || ! is_bool($problem->retryable ?? null)
        ) {
            throw new InvalidArgumentException('Invalid Wire request_rejection problem envelope.');
        }

        [$operationId, $digest] = $this->safeReceiptCorrelation($request);

        return new WireReceipt($operationId, $digest, new WireResult(
            $response->status,
            WireOutcome::NotApplied,
            problem: $problem,
        ));
    }

    private function rejectionRequestHash(WireRequest $r): string
    {
        $headerNames = [
            $this->headers->context(),
            $this->headers->signature(),
            $this->headers->operationId(),
            $this->headers->idempotencyKey(),
            $this->headers->deadline(),
            $this->headers->digest(),
            $this->headers->contractHash(),
            'Traceparent',
        ];
        if (strcasecmp($this->headers->idempotencyKey(), 'Idempotency-Key') !== 0) {
            $headerNames[] = 'Idempotency-Key';
        }

        $hash = hash_init('sha256');
        hash_update($hash, "wire-rejection-request/v1\0");
        self::hashPart($hash, $r->method);
        self::hashPart($hash, $r->path);
        self::hashPart($hash, $r->body);

        foreach ($headerNames as $name) {
            $values = [];
            foreach ($r->headers as $key => $value) {
                if (strcasecmp($key, $name) !== 0) {
                    continue;
                }
                foreach ((array) $value as $item) {
                    $values[] = $item;
                }
            }
            hash_update($hash, pack('N', count($values)));
            foreach ($values as $item) {
                self::hashPart($hash, $item);
            }
        }

        return hash_final($hash);
    }

    private static function hashPart(HashContext $hash, string $part): void
    {
        hash_update($hash, pack('J', strlen($part)));
        hash_update($hash, $part);
    }

    /** @return array<string, string> */
    private function responseHeaders(string $signature, bool $replayed, ?int $retryAfter): array
    {
        $headers = [
            'Content-Type' => 'application/json',
            'Cache-Control' => 'no-store',
            $this->headers->signature() => $signature,
            $this->headers->replayed() => $replayed ? 'true' : 'false',
        ];
        if ($retryAfter !== null) {
            $headers['Retry-After'] = (string) $retryAfter;
        }

        return $headers;
    }

    private function safeRequestSignature(WireRequest $request): string
    {
        try {
            return $request->header($this->headers->signature()) ?? '';
        } catch (WireError) {
            return '';
        }
    }

    /** @return array{string, JcsDigest, ?string} */
    private function safeReceiptCorrelation(WireRequest $request): array
    {
        try {
            $operationId = $request->header($this->headers->operationId()) ?? '';
        } catch (WireError) {
            $operationId = '';
        }

        try {
            $rawDigest = $request->header($this->headers->digest()) ?? '';
            $digest = new JcsDigest($rawDigest);
        } catch (InvalidArgumentException|WireError) {
            $digest = JcsDigest::ofCanonical(substr($request->body, 0, self::MAX_REJECTION_BODY_BYTES));
        }

        try {
            $traceparent = $request->header('Traceparent');
        } catch (WireError) {
            $traceparent = null;
        }

        return [$operationId, $digest, $traceparent];
    }

    private function extractIdempotencyKey(WireRequest $request): ?string
    {
        $canonical = $request->header($this->headers->idempotencyKey());
        if (strcasecmp($this->headers->idempotencyKey(), 'Idempotency-Key') === 0) {
            return $canonical;
        }

        $legacy = $request->header('Idempotency-Key');
        if ($canonical !== null && $legacy !== null) {
            throw new WireError('invalid_header', 400, 'Conflicting Wire idempotency key headers.');
        }

        return $canonical ?? $legacy;
    }

    private static function extractResponseHeader(WireResponse $response, string $name): ?string
    {
        $result = null;
        foreach ($response->headers as $key => $value) {
            if (strcasecmp($key, $name) !== 0) {
                continue;
            }
            if ($result !== null || (is_array($value) && count($value) !== 1)) {
                throw new InvalidArgumentException('Repeated Wire response header.');
            }
            $result = is_array($value) ? $value[0] : $value;
        }

        return $result;
    }

    private static function assertPhpRepresentable(mixed $value, int $depth): void
    {
        if (! $value instanceof ParsedJsonObject && ! is_array($value)) {
            return;
        }
        if ($depth > self::PHP_JSON_MAX_CONTAINERS) {
            throw new JsonException('Maximum stack depth exceeded');
        }
        if ($value instanceof ParsedJsonObject) {
            foreach ($value->members as $key => $member) {
                if (str_starts_with((string) $key, "\0")) {
                    throw new JsonException('The decoded property name is invalid');
                }
                self::assertPhpRepresentable($member, $depth + 1);
            }

            return;
        }
        foreach ($value as $member) {
            self::assertPhpRepresentable($member, $depth + 1);
        }
    }

    private static function toStdClass(mixed $value): mixed
    {
        if ($value instanceof ParsedJsonObject) {
            $object = new stdClass;
            foreach ($value->members as $key => $member) {
                $object->{(string) $key} = self::toStdClass($member);
            }

            return $object;
        }
        if (is_array($value)) {
            return array_map(self::toStdClass(...), $value);
        }

        return $value;
    }

    /** @return array{string, JcsDigest} */
    private function inspectPayload(string $json): array
    {
        try {
            $parsed = StreamingJsonLexer::scan($json, true);
            if (! $parsed instanceof ParsedJsonObject) {
                throw new JsonException('Wire payload must be a JSON object.');
            }
            self::assertPhpRepresentable($parsed, 1);
            $canonical = $this->jcs->canonicalizeValue($parsed, true);
        } catch (DuplicateJsonKeyException) {
            throw new WireError('duplicate_json_key', 400, 'Wire payload contains a duplicate JSON key.');
        } catch (JsonException) {
            throw new WireError('invalid_json', 400, 'Wire payload must be a JSON object with safe integer numbers.');
        }

        return [$canonical, JcsDigest::ofCanonical($canonical)];
    }

    private function validateIdentity(WireOperation $operation, string $id, ?string $key, string $traceparent): void
    {
        if (! UuidV7::isValid($id) || ! self::validTraceparent($traceparent)) {
            throw new WireError('invalid_request', 400, 'Invalid Wire operation ID or traceparent.');
        }
        if (($operation->mutation && $key === null)
            || ($key !== null && preg_match('/\A[A-Za-z0-9:._-]{1,128}\z/', $key) !== 1)
        ) {
            throw new WireError('invalid_idempotency_key', 400, 'Missing or invalid Wire idempotency key.');
        }
    }

    private static function validTraceparent(string $header): bool
    {
        return preg_match('/\A00-(?!0{32}-)[0-9a-f]{32}-(?!0{16}-)[0-9a-f]{16}-[0-9a-f]{2}\z/', $header) === 1;
    }

    private static function parseDeadline(?string $value): int
    {
        if ($value === null || preg_match('/\A(?:0|[1-9][0-9]{0,5})\z/', $value) !== 1
            || (int) $value > WireDeadlineBudget::MAX_MS
        ) {
            throw new WireError('invalid_deadline', 400, 'Invalid or missing Wire deadline header.');
        }

        return (int) $value;
    }

    private static function requestSigningString(
        WireOperation $operation,
        string $context,
        ?string $idempotencyKey,
        JcsDigest $digest,
        int $deadlineMs,
    ): string {
        return implode("\n", [
            'v1', $operation->method, $operation->path, $context, $idempotencyKey ?? '', $digest->value, (string) $deadlineMs,
        ]);
    }

    private function verifyResponseContext(mixed $claims, string $remoteCell): void
    {
        if (! $claims instanceof stdClass) {
            throw new InvalidArgumentException('Invalid Wire response context.');
        }
        $context = WireContext::fromClaims(get_object_vars($claims), $this->headers, true, isResponse: true);
        $this->verifier->verifyContext($context, $this->headers->localCell, ($this->unixMs)());
        if ($context->issuerCell !== $remoteCell) {
            throw new InvalidArgumentException('Invalid Wire response issuer.');
        }
    }

    /**
     * Bind the response to the exact request signature, HTTP status, and complete unsigned envelope.
     *
     * @param  array<array-key, mixed>  $envelope
     */
    private function responseSigningString(string $requestSignature, int $status, array $envelope): string
    {
        $canonical = $this->jcs->canonicalizeValue($envelope, true);

        return "v1-response\n".$requestSignature."\n".$status."\n".JcsDigest::ofCanonical($canonical)->value;
    }
}
