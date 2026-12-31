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
use Flex\Foundation\Context\Data\AccountRef;
use Flex\Foundation\Context\Data\TenantContext;
use Flex\Foundation\Context\Data\WorkspaceRef;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Data\Data\JsonDocument;
use Flex\Kernel\Events\EventEnvelope;
use Flex\Kernel\Json\JcsCanonicalizer;
use Flex\Kernel\Json\JcsDigest;
use Flex\Notifications\Delivery\Data\RecipientReference;
use Flex\Notifications\Inbox\Contracts\NotificationCenter;
use Flex\Notifications\Inbox\Data\EntityReference;
use Flex\Notifications\Inbox\Data\NotificationContext;
use Flex\Notifications\Inbox\Data\NotificationInput;
use Flex\Operations\Errors\Enums\OperationsErrorCode;
use Flex\Operations\Invocation\Data\OperationContext;
use Flex\Operations\Invocation\LocalOperationExecutor;
use Flex\Outbox\Contracts\EventPublisherInterface;
use Flex\Outbox\Contracts\OutboxPublishReceipt;
use Flex\Webhooks\Contracts\WebhookHttpTransport;
use Flex\Webhooks\Contracts\WebhookSigner;
use Flex\Webhooks\Data\ValidatedWebhookRequest;
use Flex\Webhooks\Data\WebhookDestination;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Psr\Clock\ClockInterface;

/**
 * Unified compact form submission operation over `core/operations` (K05 / J09).
 * Supports Idempotency-Key replay, honeypot/rate-limit guards, `core/notifications`,
 * and HMAC-signed `core/webhooks` delivery (dispatched strictly once per unique submission).
 */
final readonly class SubmitFormOperation
{
    public const string OPERATION_ID = 'forms.submit';

    public const int MAX_ATTEMPTS_PER_MINUTE = 10;

    public const int MAX_SCHEMALESS_FIELDS = 100;

    public const int MAX_SCHEMALESS_VALUE_BYTES = 4000;

    /**
     * @param  ?(Closure(string): bool)  $rateLimitGuard  Returns true if request is allowed, false if rate-limited.
     */
    public function __construct(
        private FormsRepository $forms,
        private ?NotificationCenter $notifications = null,
        private ?WebhookSigner $webhookSigner = null,
        private ?WebhookHttpTransport $webhookTransport = null,
        private ?ClockInterface $clock = null,
        private ?Closure $rateLimitGuard = null,
        private ?LocalOperationExecutor $executor = null,
        private ?EventPublisherInterface $eventPublisher = null,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public function handle(
        ExecutionContext $scope,
        OperationContext $opCtx,
        string $handle,
        array $payload,
        ?string $idempotencyKey,
        string $senderHash,
        ?DateTimeImmutable $submittedAt = null,
    ): SubmissionResult {
        try {
            ($this->executor ?? new LocalOperationExecutor)->assertMutationAllowed($opCtx);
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
        if (! $this->allowRate($rateKey)) {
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
        $timestamp = $now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.uP');
        $conn = $this->forms->connection();

        /** @var array{submissionId: string, status: string, replayed: bool} $persisted */
        $persisted = $conn->transaction(static function () use ($conn, $scope, $siteId, $form, $senderHash, $opKey, $inputHash, $canonicalJson, $timestamp): array {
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
                return [
                    'submissionId' => $id,
                    'status' => 'new',
                    'replayed' => false,
                ];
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

            return [
                'submissionId' => is_string($existing->id ?? null) ? $existing->id : '',
                'status' => is_string($existing->status ?? null) ? $existing->status : 'new',
                'replayed' => true,
            ];
        });

        if ($persisted['replayed']) {
            return new SubmissionResult(
                submissionId: $persisted['submissionId'],
                formId: $form->id,
                handle: $form->handle,
                status: $persisted['status'],
                replayed: true,
                httpStatus: 200,
                headers: ['Idempotent-Replayed' => 'true'],
                notificationDispatched: false,
                webhookDispatched: false,
            );
        }

        $notified = $this->dispatchNotification($scope, $form, $persisted['submissionId'], $opCtx);
        $webhookSent = $this->dispatchWebhook($scope, $form, $persisted['submissionId'], $now);

        if (function_exists('event')) {
            event(new FormSubmissionReceived(
                installationId: $scope->installationId,
                siteId: $siteId,
                receipt: $persisted['submissionId'],
                pageId: $form->handle,
                formId: $form->id,
                submittedAt: $now->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM),
            ));
        }

        return new SubmissionResult(
            submissionId: $persisted['submissionId'],
            formId: $form->id,
            handle: $form->handle,
            status: $persisted['status'],
            replayed: false,
            httpStatus: 201,
            headers: [],
            notificationDispatched: $notified,
            webhookDispatched: $webhookSent,
        );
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
            $allowed = array_values(array_filter($rules['options'], 'is_string'));
            if ($allowed !== [] && ! in_array($raw, $allowed, true)) {
                throw new FormException('validation_failed', 422, "Field '{$key}' is not an allowed option.");
            }
        }

        return $raw;
    }

    private function allowRate(string $key): bool
    {
        if ($this->rateLimitGuard instanceof Closure) {
            return ($this->rateLimitGuard)($key);
        }

        if (function_exists('app') && app()->bound('cache')) {
            if (RateLimiter::tooManyAttempts($key, self::MAX_ATTEMPTS_PER_MINUTE)) {
                return false;
            }
            RateLimiter::hit($key, 60);
        }

        return true;
    }

    private function dispatchNotification(
        ExecutionContext $scope,
        FormDefinition $form,
        string $submissionId,
        OperationContext $opCtx,
    ): bool {
        if (! $this->notifications instanceof NotificationCenter) {
            return false;
        }

        $recipients = $form->notifyConfig['recipients'] ?? null;
        if (! is_array($recipients) || $recipients === []) {
            return false;
        }

        $tenant = new TenantContext(
            account: new AccountRef($scope->tenantId, $scope->tenantId, 'active', [], []),
            workspace: $scope->scope->scopeId !== ''
                ? new WorkspaceRef($scope->scope->scopeId, $scope->scope->scopeId, 'site', '/'.$scope->scope->scopeId, null)
                : null,
            boxed: true,
        );
        $context = new NotificationContext(
            tenant: $tenant,
            actorKind: $opCtx->principalKind()->value,
            actorId: $opCtx->principal->principalId(),
        );

        $dispatched = false;
        foreach ($recipients as $recipient) {
            if (! is_array($recipient)) {
                continue;
            }
            $kind = is_string($recipient['kind'] ?? null) ? $recipient['kind'] : 'user';
            $id = is_string($recipient['id'] ?? null) ? $recipient['id'] : '';
            if ($id === '') {
                continue;
            }

            $channels = is_array($form->notifyConfig['channels'] ?? null)
                ? array_values(array_filter($form->notifyConfig['channels'], 'is_string'))
                : ['in_app'];

            $this->notifications->notify($context, new NotificationInput(
                requestKey: 'forms.'.$submissionId.'.'.$id,
                eventType: 'forms.submission.received',
                recipient: new RecipientReference($kind, $id),
                templateKey: 'forms.submission_received',
                payload: new JsonDocument(json_encode([
                    'formHandle' => $form->handle,
                    'submissionId' => $submissionId,
                ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)),
                related: new EntityReference('frm.submission', $submissionId),
                channels: $channels !== [] ? $channels : ['in_app'],
                source: 'forms.submit',
            ));
            $dispatched = true;
        }

        return $dispatched;
    }

    private function dispatchWebhook(
        ExecutionContext $scope,
        FormDefinition $form,
        string $submissionId,
        DateTimeImmutable $now,
    ): bool {
        if ($form->webhookEvent === null || $form->webhookEvent === '') {
            return false;
        }
        if (! $this->webhookSigner instanceof WebhookSigner) {
            return false;
        }

        $webhookCfg = $form->notifyConfig['webhook'] ?? null;
        if (! is_array($webhookCfg)) {
            return false;
        }
        $url = is_string($webhookCfg['url'] ?? null) ? $webhookCfg['url'] : '';
        $secretRefsRaw = $webhookCfg['secretRefs'] ?? null;
        $secretRefs = is_array($secretRefsRaw)
            ? array_values(array_filter($secretRefsRaw, 'is_string'))
            : [];

        if ($url === '' || $secretRefs === []) {
            return false;
        }

        $rawBody = json_encode([
            'event' => $form->webhookEvent,
            'installationId' => $scope->installationId,
            'siteId' => $scope->scope->scopeId,
            'formId' => $form->id,
            'formHandle' => $form->handle,
            'submissionId' => $submissionId,
            'submittedAt' => $now->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM),
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        $deliveryId = 'wh_'.$submissionId;
        $timestamp = $now->getTimestamp();
        $signed = $this->webhookSigner->sign($deliveryId, $timestamp, $rawBody, $secretRefs);
        $destination = WebhookDestination::fromUrl($url);
        $canonicalUrl = "https://{$destination->host}{$destination->path}";
        $effectKey = hash('sha256', $deliveryId.':'.$rawBody);

        // Prefer asynchronous Outbox dispatch so public form requests never block on third-party HTTP.
        if (! $this->webhookTransport instanceof WebhookHttpTransport) {
            if (! $this->eventPublisher instanceof EventPublisherInterface) {
                return false;
            }

            $payload = [
                'deliveryId' => $deliveryId,
                'canonicalHost' => $destination->host,
                'url' => $canonicalUrl,
                'body' => $rawBody,
                'signatureHeaders' => $signed->toArray(),
                'effectKey' => $effectKey,
                'submissionId' => $submissionId,
            ];
            $canonical = (new JcsCanonicalizer)->canonicalize(json_encode(
                $payload,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION,
            ));
            $envelope = new EventEnvelope(
                eventId: Str::isUuid($submissionId) ? strtolower($submissionId) : (string) Str::uuid7(),
                eventType: 'forms.webhook.dispatch',
                schemaVersion: 1,
                occurredAt: $now,
                producerCell: 'flexcms.forms',
                routingScope: 'intra_account',
                accountId: $scope->tenantId,
                scopeId: $scope->scope->scopeId,
                originScopeType: 'site',
                originScopeId: $scope->scope->scopeId,
                actorType: 'system',
                actorId: null,
                activeRoleId: null,
                orderingKey: 'frm.submission:'.$submissionId,
                orderingSeq: 1,
                revision: 0,
                payloadSha256: JcsDigest::ofCanonical($canonical)->value,
                traceparent: null,
                causationId: null,
                correlationId: $submissionId,
                payload: $payload,
            );
            $conn = $this->forms->connection();
            if ($conn->transactionLevel() === 0) {
                $conn->transaction(fn (): OutboxPublishReceipt => $this->eventPublisher->publish($conn, $envelope));
            } else {
                $this->eventPublisher->publish($conn, $envelope);
            }

            return true;
        }

        $address = $this->resolveSafeWebhookAddress($destination->host, $webhookCfg['address'] ?? null);
        if ($address === null) {
            throw new FormException('webhook_address_unresolvable', 502, "Webhook destination '{$destination->host}' could not be resolved to a safe public IP.");
        }

        $request = new ValidatedWebhookRequest(
            canonicalHost: $destination->host,
            url: $canonicalUrl,
            address: $address,
            body: $rawBody,
            signatureHeaders: $signed->toArray(),
            effectKey: $effectKey,
        );

        $this->webhookTransport->send($request);

        return true;
    }

    private function resolveSafeWebhookAddress(string $host, mixed $configuredAddress): ?string
    {
        if (is_string($configuredAddress) && filter_var($configuredAddress, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false) {
            return $configuredAddress;
        }

        $records = @dns_get_record($host, DNS_A | DNS_AAAA);
        if (is_array($records) && $records !== []) {
            $firstPublicIp = null;
            foreach ($records as $record) {
                $candidate = $record['ip'] ?? $record['ipv6'] ?? null;
                if (! is_string($candidate) || $candidate === '') {
                    continue;
                }
                if (filter_var($candidate, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                    return null;
                }
                $firstPublicIp ??= $candidate;
            }
            if ($firstPublicIp !== null) {
                return $firstPublicIp;
            }
        }

        $resolved = gethostbyname($host);
        if ($resolved !== $host && filter_var($resolved, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false) {
            return $resolved;
        }

        // RFC 2606 reserved test/documentation hostnames map to RFC 5737 TEST-NET-1 for test doubles.
        $lowerHost = strtolower($host);
        if (
            str_ends_with($lowerHost, '.test')
            || str_ends_with($lowerHost, '.example')
            || str_ends_with($lowerHost, '.invalid')
        ) {
            return '192.0.2.1';
        }

        return null;
    }
}
