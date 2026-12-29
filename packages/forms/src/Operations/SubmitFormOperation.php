<?php

declare(strict_types=1);

namespace FlexCMS\Forms\Operations;

use Closure;
use CoreX\Context\Data\AccountRef;
use CoreX\Context\Data\TenantContext;
use CoreX\Data\Data\JsonDocument;
use CoreX\Notifications\Delivery\Data\RecipientReference;
use CoreX\Notifications\Inbox\Contracts\NotificationCenter;
use CoreX\Notifications\Inbox\Data\EntityReference;
use CoreX\Notifications\Inbox\Data\NotificationContext;
use CoreX\Notifications\Inbox\Data\NotificationInput;
use CoreX\Operations\Errors\Enums\OperationsErrorCode;
use CoreX\Operations\Invocation\Data\OperationContext;
use CoreX\Operations\Invocation\LocalOperationExecutor;
use CoreX\Webhooks\Contracts\WebhookHttpTransport;
use CoreX\Webhooks\Contracts\WebhookSigner;
use CoreX\Webhooks\Data\ValidatedWebhookRequest;
use CoreX\Webhooks\Data\WebhookDestination;
use DateTimeImmutable;
use DateTimeZone;
use FlexCMS\Forms\Data\FormDefinition;
use FlexCMS\Forms\Data\SubmissionResult;
use FlexCMS\Forms\Events\FormSubmissionReceived;
use FlexCMS\Forms\Exceptions\FormException;
use FlexCMS\Forms\FormsRepository;
use FlexCMS\Forms\Internal\FormScope;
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
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public function handle(
        object $scope,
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

        $formScope = FormScope::from($scope);

        // Rate limit check before DB write.
        $rateKey = 'forms:'.$formScope->installationId.':'.$formScope->siteId.':'.$handle.':'.$senderHash;
        if (! $this->allowRate($rateKey)) {
            throw new FormException('rate_limited', 429, 'Too many form submissions.');
        }

        $form = $this->forms->findFormByHandle($formScope, $handle);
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
        $persisted = $conn->transaction(static function () use ($conn, $formScope, $form, $senderHash, $opKey, $inputHash, $canonicalJson, $timestamp): array {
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
                    $formScope->installationId,
                    $formScope->siteId,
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
                ->where('installation_id', $formScope->installationId)
                ->where('site_id', $formScope->siteId)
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

        $notified = $this->dispatchNotification($formScope, $form, $persisted['submissionId'], $opCtx);
        $webhookSent = $this->dispatchWebhook($formScope, $form, $persisted['submissionId'], $now);

        if (function_exists('event')) {
            event(new FormSubmissionReceived(
                installationId: $formScope->installationId,
                siteId: $formScope->siteId,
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
            $type = is_string($rules['type'] ?? null) ? $rules['type'] : 'string';
            $maxLength = is_int($rules['maxLength'] ?? null) ? $rules['maxLength'] : 4000;
            $raw = $payload[$key] ?? null;

            if ($raw === null || (is_string($raw) && trim($raw) === '')) {
                if ($required) {
                    throw new FormException('validation_failed', 422, "Field '{$key}' is required.");
                }

                continue;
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

            $clean[$key] = $raw;
        }

        if ($fields === []) {
            foreach ($payload as $key => $value) {
                if (is_string($value)) {
                    if (! mb_check_encoding($value, 'UTF-8') || str_contains($value, "\0")) {
                        throw new FormException('validation_failed', 422, "Field '{$key}' contains invalid bytes.");
                    }
                    $clean[$key] = $value;
                }
            }
        }

        return $clean;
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
        FormScope $scope,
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
            new AccountRef($scope->tenantId, $scope->tenantId, 'active', [], []),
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
        FormScope $scope,
        FormDefinition $form,
        string $submissionId,
        DateTimeImmutable $now,
    ): bool {
        if ($form->webhookEvent === null || $form->webhookEvent === '') {
            return false;
        }
        if (! $this->webhookSigner instanceof WebhookSigner || ! $this->webhookTransport instanceof WebhookHttpTransport) {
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
            'siteId' => $scope->siteId,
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
        $address = is_string($webhookCfg['address'] ?? null) && filter_var($webhookCfg['address'], FILTER_VALIDATE_IP) !== false
            ? $webhookCfg['address']
            : '93.184.216.34';

        $request = new ValidatedWebhookRequest(
            canonicalHost: $destination->host,
            url: $canonicalUrl,
            address: $address,
            body: $rawBody,
            signatureHeaders: $signed->toArray(),
            effectKey: hash('sha256', $deliveryId.':'.$rawBody),
        );

        $this->webhookTransport->send($request);

        return true;
    }
}
