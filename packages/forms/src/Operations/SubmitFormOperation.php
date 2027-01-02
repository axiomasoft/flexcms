<?php

declare(strict_types=1);

namespace Flex\Forms\Operations;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Flex\Forms\Data\FormDefinition;
use Flex\Forms\Data\SubmissionResult;
use Flex\Forms\Events\FormSubmissionReceived;
use Flex\Forms\Exceptions\FormException;
use Flex\Forms\FormsRepository;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Kernel\Events\EventEnvelope;
use Flex\Kernel\Json\JcsCanonicalizer;
use Flex\Kernel\Json\JcsDigest;
use Flex\Operations\Errors\Enums\OperationsErrorCode;
use Flex\Operations\Invocation\Data\OperationContext;
use Flex\Operations\Invocation\Enums\ExecutionMode;
use Flex\Operations\Invocation\LocalOperationExecutor;
use Flex\Outbox\Contracts\EventPublisherInterface;
use Flex\Sdk\Attributes\IdempotencyPolicy;
use Flex\Sdk\Attributes\Operation;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Psr\Clock\ClockInterface;

/**
 * Unified compact form submission operation over `core/operations` (K05 / J09).
 * Persists the submission and a non-PII `forms.submission.received` v1 outbox event
 * atomically in a single database transaction; notifications and HMAC-signed webhooks
 * are delivered asynchronously and idempotently by `DeliverFormSubmissionConsumer`.
 */
#[Operation(id: self::OPERATION_ID, mutation: true, idempotency: IdempotencyPolicy::OPTIONAL, version: 'v2')]
final readonly class SubmitFormOperation
{
    public const string OPERATION_ID = 'forms.submit';

    public const string EVENT_SUBMISSION_RECEIVED = 'forms.submission.received';

    public const int EVENT_VERSION = 1;

    public const int MAX_SCHEMALESS_FIELDS = 100;

    public const int MAX_SCHEMALESS_VALUE_BYTES = 4000;

    /**
     * @param  Closure(string): bool  $rateLimitGuard  Returns true if request is allowed, false if rate-limited.
     */
    public function __construct(
        private FormsRepository $forms,
        private Closure $rateLimitGuard,
        private ?ClockInterface $clock = null,
        private ?Dispatcher $events = null,
        private ?LocalOperationExecutor $executor = null,
        private ?EventPublisherInterface $eventPublisher = null,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     * @param  (Closure(): void)|null  $beforePersist  Revalidate browser-specific admission inside the write transaction.
     */
    public function handle(
        ExecutionContext $scope,
        OperationContext $opCtx,
        string $handle,
        array $payload,
        ?string $idempotencyKey,
        string $senderHash,
        ?DateTimeImmutable $submittedAt = null,
        ?Closure $beforePersist = null,
    ): SubmissionResult {
        try {
            if ($this->executor instanceof LocalOperationExecutor) {
                $this->executor->assertMutationAllowed($opCtx);
            } elseif ($opCtx->executionMode === ExecutionMode::LocalFastRead) {
                throw new InvalidArgumentException('Mutations are forbidden in ExecutionMode::LocalFastRead.');
            }
        } catch (InvalidArgumentException $e) {
            throw new FormException('local_fast_read_mutation_forbidden', 400, $e->getMessage(), $e);
        }

        if ($idempotencyKey === null || trim($idempotencyKey) === '') {
            throw new FormException(
                OperationsErrorCode::MissingIdempotencyKey->value,
                400,
                'Idempotency-Key is required for form submissions.',
            );
        }

        $opKey = trim($idempotencyKey);
        if (strlen($opKey) > 64) {
            throw new FormException('invalid_idempotency_key', 422, 'Idempotency-Key must be at most 64 bytes.');
        }

        if (preg_match('/\A[0-9a-f]{64}\z/D', $senderHash) !== 1) {
            throw new FormException('invalid_sender_hash', 422, 'sender_hash must be a lowercase SHA-256 hex string.');
        }

        // Honeypot check (reject non-empty _hp before DB access).
        if (array_key_exists('_hp', $payload)) {
            $hp = $payload['_hp'];
            if (! is_string($hp) || trim($hp) !== '') {
                throw new FormException('honeypot_triggered', 422, 'Form submission rejected.');
            }
            unset($payload['_hp']);
        }

        // Rate limit check before DB write.
        $siteId = $scope->scope->scopeId;
        $rateKey = 'forms:'.$scope->installationId.':'.$siteId.':'.$handle.':'.$senderHash;
        if (! ($this->rateLimitGuard)($rateKey)) {
            throw new FormException('rate_limited', 429, 'Too many form submissions.');
        }

        $form = $this->forms->findFormByHandle($scope, $handle);
        if (! $form instanceof FormDefinition || ! $form->isActive) {
            throw new FormException('form_not_found', 404, "Form '{$handle}' not found or inactive.");
        }

        $validated = $this->validatePayload($form, $payload);
        ksort($validated);
        $canonicalJson = json_encode($validated, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $inputHash = hash('sha256', $canonicalJson);

        $now = $submittedAt ?? ($this->clock?->now() ?? new DateTimeImmutable('now', new DateTimeZone('UTC')));
        $utcNow = $now->setTimezone(new DateTimeZone('UTC'));
        $timestamp = $utcNow->format('Y-m-d H:i:s.uP');
        $submittedAtIso = $utcNow->format(DATE_ATOM);
        $conn = $this->forms->connection();
        $eventPublisher = $this->eventPublisher;
        $actorKind = $opCtx->principalKind()->value;
        $actorId = $opCtx->principal->principalId();

        $persisted = $conn->transaction(static function () use (
            $conn,
            $scope,
            $siteId,
            $form,
            $senderHash,
            $opKey,
            $inputHash,
            $canonicalJson,
            $timestamp,
            $utcNow,
            $submittedAtIso,
            $eventPublisher,
            $actorKind,
            $actorId,
            $beforePersist,
        ): SubmissionResult {
            if ($beforePersist instanceof Closure) {
                $beforePersist();
            }
            $id = (string) Str::uuid7();
            $inserted = $conn->select(
                <<<'SQL'
                INSERT INTO frm_submissions (
                    id, installation_id, site_id, form_id, sender_hash, operation_key,
                    input_hash, payload_json, status, created_at
                ) VALUES (
                    ?::uuid, ?::uuid, ?::uuid, ?::uuid, ?, ?,
                    ?, ?::jsonb, 'new', ?::timestamptz
                )
                ON CONFLICT (installation_id, site_id, form_id, sender_hash, operation_key) DO NOTHING
                RETURNING id
                SQL,
                [
                    $id,
                    $scope->installationId,
                    $siteId,
                    $form->id,
                    $senderHash,
                    $opKey,
                    $inputHash,
                    $canonicalJson,
                    $timestamp,
                ],
            );

            if ($inserted !== []) {
                $outboxEventId = null;
                if ($eventPublisher instanceof EventPublisherInterface) {
                    $eventPayload = [
                        '_context' => $scope->toScalarProjection(),
                        '_eventVersion' => self::EVENT_VERSION,
                        'installationId' => $scope->installationId,
                        'siteId' => $siteId,
                        'formId' => $form->id,
                        'formHandle' => $form->handle,
                        'submissionId' => $id,
                        'actorKind' => $actorKind,
                        'actorId' => $actorId,
                        'submittedAt' => $submittedAtIso,
                    ];
                    $canonicalPayload = (new JcsCanonicalizer)->canonicalize(json_encode(
                        $eventPayload,
                        JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION,
                    ));
                    $envelope = new EventEnvelope(
                        eventId: $id,
                        eventType: self::EVENT_SUBMISSION_RECEIVED,
                        schemaVersion: self::EVENT_VERSION,
                        occurredAt: $utcNow,
                        producerCell: 'flexcms.forms',
                        routingScope: 'intra_account',
                        accountId: $scope->tenantId,
                        scopeId: $siteId,
                        originScopeType: 'site',
                        originScopeId: $siteId,
                        actorType: 'system',
                        actorId: null,
                        activeRoleId: null,
                        // One unavailable recipient must not hold the other submissions of the form.
                        orderingKey: 'frm.submission:'.$id,
                        orderingSeq: 1,
                        revision: 0,
                        payloadSha256: JcsDigest::ofCanonical($canonicalPayload)->value,
                        traceparent: null,
                        causationId: null,
                        correlationId: $id,
                        payload: $eventPayload,
                    );
                    $outboxEventId = $eventPublisher->publish($conn, $envelope)->eventId;
                }

                return new SubmissionResult(
                    submissionId: $id,
                    formId: $form->id,
                    handle: $form->handle,
                    status: 'new',
                    replayed: false,
                    outboxEventId: $outboxEventId,
                );
            }

            $existing = $conn->table('frm_submissions')
                ->where('installation_id', $scope->installationId)
                ->where('site_id', $siteId)
                ->where('form_id', $form->id)
                ->where('sender_hash', $senderHash)
                ->where('operation_key', $opKey)
                ->first();

            if (! $existing instanceof \stdClass) {
                throw new FormException('storage', 503, 'Submission conflict could not be resolved.');
            }

            $storedHash = is_string($existing->input_hash ?? null) ? $existing->input_hash : '';
            if (! hash_equals($storedHash, $inputHash)) {
                throw new FormException(
                    OperationsErrorCode::IdempotencyPayloadMismatch->value,
                    422,
                    'Idempotency-Key was already used with a different submission payload.',
                );
            }

            return new SubmissionResult(
                submissionId: is_string($existing->id ?? null) ? $existing->id : '',
                formId: $form->id,
                handle: $form->handle,
                status: is_string($existing->status ?? null) ? $existing->status : 'new',
                replayed: true,
                httpStatus: 200,
                headers: ['Idempotent-Replayed' => 'true'],
            );
        });

        if (! $persisted->replayed) {
            $this->events?->dispatch(new FormSubmissionReceived(
                installationId: $scope->installationId,
                siteId: $siteId,
                receipt: $persisted->submissionId,
                pageId: $form->handle,
                formId: $form->id,
                submittedAt: $submittedAtIso,
            ));
        }

        return $persisted;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function validatePayload(FormDefinition $form, array $payload): array
    {
        $fields = $form->schemaJson['fields'] ?? [];
        if (! is_array($fields)) {
            $fields = [];
        }

        $clean = [];
        foreach ($fields as $key => $rules) {
            if (! is_string($key) || ! is_array($rules)) {
                continue;
            }
            $required = (bool) ($rules['required'] ?? false);
            $type = is_string($rules['type'] ?? null) ? strtolower($rules['type']) : 'string';
            $maxLength = is_int($rules['maxLength'] ?? null) ? $rules['maxLength'] : 4000;
            $raw = $payload[$key] ?? null;

            if ($raw === null || (is_string($raw) && trim($raw) === '')) {
                if ($required) {
                    throw new FormException('validation_failed', 422, "Field '{$key}' is required.");
                }

                continue;
            }

            $clean[$key] = $this->coerceAndValidateField($key, $type, $rules, $raw, $maxLength);
        }

        if ($fields === []) {
            if (count($payload) > self::MAX_SCHEMALESS_FIELDS) {
                throw new FormException('validation_failed', 422, 'Form payload exceeds maximum allowed field count.');
            }
            foreach ($payload as $key => $value) {
                if (is_string($value)) {
                    if (! mb_check_encoding($value, 'UTF-8') || str_contains($value, "\0") || strlen($value) > self::MAX_SCHEMALESS_VALUE_BYTES) {
                        throw new FormException('validation_failed', 422, "Field '{$key}' contains invalid bytes or exceeds maximum length.");
                    }
                    $clean[$key] = $value;
                } elseif (is_float($value)) {
                    if (! is_finite($value)) {
                        throw new FormException('validation_failed', 422, "Field '{$key}' must be a finite number.");
                    }
                    $clean[$key] = $value;
                } elseif (is_int($value) || is_bool($value)) {
                    $clean[$key] = $value;
                }
            }
        }

        return $clean;
    }

    /**
     * @param  array<array-key, mixed>  $rules
     */
    private function coerceAndValidateField(string $key, string $type, array $rules, mixed $raw, int $maxLength): mixed
    {
        if (in_array($type, ['boolean', 'bool'], true)) {
            if (is_bool($raw)) {
                return $raw;
            }
            if (is_int($raw) && ($raw === 0 || $raw === 1)) {
                return $raw === 1;
            }
            if (is_string($raw)) {
                $normalized = strtolower(trim($raw));
                if (in_array($normalized, ['1', 'true', 'yes', 'on'], true)) {
                    return true;
                }
                if (in_array($normalized, ['0', 'false', 'no', 'off'], true)) {
                    return false;
                }
            }
            throw new FormException('validation_failed', 422, "Field '{$key}' must be a boolean.");
        }

        if (in_array($type, ['integer', 'int'], true)) {
            if (is_int($raw)) {
                $intVal = $raw;
            } elseif (is_string($raw) && preg_match('/\A-?[0-9]+\z/', trim($raw)) === 1) {
                $intVal = (int) trim($raw);
            } else {
                throw new FormException('validation_failed', 422, "Field '{$key}' must be an integer.");
            }
            if (isset($rules['min']) && is_numeric($rules['min']) && $intVal < (int) $rules['min']) {
                throw new FormException('validation_failed', 422, "Field '{$key}' is below minimum value.");
            }
            if (isset($rules['max']) && is_numeric($rules['max']) && $intVal > (int) $rules['max']) {
                throw new FormException('validation_failed', 422, "Field '{$key}' exceeds maximum value.");
            }

            return $intVal;
        }

        if (in_array($type, ['number', 'float', 'decimal'], true)) {
            if (is_int($raw) || is_float($raw)) {
                $numVal = (float) $raw;
            } elseif (is_string($raw) && is_numeric(trim($raw))) {
                $numVal = (float) trim($raw);
            } else {
                throw new FormException('validation_failed', 422, "Field '{$key}' must be numeric.");
            }
            if (! is_finite($numVal)) {
                throw new FormException('validation_failed', 422, "Field '{$key}' must be a finite number.");
            }
            if (isset($rules['min']) && is_numeric($rules['min']) && $numVal < (float) $rules['min']) {
                throw new FormException('validation_failed', 422, "Field '{$key}' is below minimum value.");
            }
            if (isset($rules['max']) && is_numeric($rules['max']) && $numVal > (float) $rules['max']) {
                throw new FormException('validation_failed', 422, "Field '{$key}' exceeds maximum value.");
            }

            return $numVal;
        }

        if (in_array($type, ['array', 'list'], true)) {
            if (! is_array($raw) || ! array_is_list($raw)) {
                throw new FormException('validation_failed', 422, "Field '{$key}' must be a list.");
            }
            $maxItems = is_int($rules['maxItems'] ?? null) ? $rules['maxItems'] : 50;
            if (count($raw) > $maxItems) {
                throw new FormException('validation_failed', 422, "Field '{$key}' exceeds maximum item count.");
            }
            $items = [];
            foreach ($raw as $item) {
                if (is_string($item)) {
                    if (! mb_check_encoding($item, 'UTF-8') || str_contains($item, "\0") || strlen($item) > $maxLength) {
                        throw new FormException('validation_failed', 422, "Field '{$key}' contains an invalid item.");
                    }
                    $items[] = $item;
                } elseif (is_int($item) || is_float($item) || is_bool($item)) {
                    $items[] = $item;
                } else {
                    throw new FormException('validation_failed', 422, "Field '{$key}' items must be scalar values.");
                }
            }

            return $items;
        }

        if (! is_string($raw)) {
            throw new FormException('validation_failed', 422, "Field '{$key}' must be a string.");
        }
        if (! mb_check_encoding($raw, 'UTF-8') || str_contains($raw, "\0") || strlen($raw) > $maxLength) {
            throw new FormException('validation_failed', 422, "Field '{$key}' failed format constraints.");
        }
        if ($type === 'email' && filter_var($raw, FILTER_VALIDATE_EMAIL) === false) {
            throw new FormException('validation_failed', 422, "Field '{$key}' must be a valid email.");
        }
        if ($type === 'url') {
            $scheme = strtolower((string) parse_url($raw, PHP_URL_SCHEME));
            if (filter_var($raw, FILTER_VALIDATE_URL) === false || ! in_array($scheme, ['http', 'https'], true)) {
                throw new FormException('validation_failed', 422, "Field '{$key}' must be a valid HTTP(S) URL.");
            }
        }
        if ($type === 'select' && is_array($rules['options'] ?? null)) {
            $allowed = array_values(array_filter($rules['options'], is_string(...)));
            if ($allowed !== [] && ! in_array($raw, $allowed, true)) {
                throw new FormException('validation_failed', 422, "Field '{$key}' is not an allowed option.");
            }
        }

        return $raw;
    }
}
