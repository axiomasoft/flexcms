<?php

declare(strict_types=1);

namespace Flex\Webhooks\Internal;

use Closure;
use DateInterval;
use DateTimeImmutable;
use DateTimeInterface;
use Flex\Foundation\Context\Contracts\CurrentWorkScope;
use Flex\Foundation\Context\Contracts\ProviderEffectRecovery;
use Flex\Foundation\Context\Data\ProviderEffectStatus;
use Flex\Foundation\Context\Enums\ProviderObservationKind;
use Flex\Foundation\Data\Data\DataScope;
use Flex\Kernel\Support\TypedValue;
use Flex\Operations\Validation\Laravel\JsonCanonical;
use Flex\Webhooks\Contracts\WebhookDeliveryStore;
use Flex\Webhooks\Data\WebhookDelivery;
use Flex\Webhooks\Data\WebhookHttpResult;
use Flex\Webhooks\Enums\WebhookFailureReason;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Override;
use Packman\Attributes\Internal;
use Psr\Clock\ClockInterface;
use RuntimeException;

/** @internal Tenant-local webhook delivery rows. Network send stays outside this store. */
#[Internal]
final readonly class SqlWebhookDeliveryStore implements WebhookDeliveryStore
{
    private const string Table = 'sys_api_webhook_deliveries';

    /** @param Closure(): ProviderEffectRecovery $receiptRecovery */
    public function __construct(
        private Connection $connection,
        private CurrentWorkScope $contexts,
        private ClockInterface $clock,
        private WebhookRetryPolicy $retry,
        private Closure $receiptRecovery,
        private int $leaseSeconds = 30,
    ) {
        if ($leaseSeconds < 11) {
            throw new InvalidArgumentException('Webhook lease must exceed the ten-second HTTP timeout.');
        }
    }

    #[Override]
    public function find(DataScope $scope, string $id): ?WebhookDelivery
    {
        $this->assertScope($scope);
        $row = $this->scoped($scope)->where('id', $id)->first();

        return $row === null ? null : $this->delivery($row);
    }

    #[Override]
    public function forEvent(DataScope $scope, string $eventId): array
    {
        $this->assertScope($scope);
        $rows = $this->scoped($scope)->where('event_id', $eventId)->orderBy('id')->get();
        $deliveries = [];

        foreach ($rows as $row) {
            $deliveries[] = $this->delivery($row);
        }

        return $deliveries;
    }

    public function claim(DataScope $scope, string $worker): ?WebhookDelivery
    {
        $this->assertScope($scope);
        $this->assertIdentifier(value: $worker, name: 'worker');

        return $this->connection->transaction(function () use ($scope, $worker): ?WebhookDelivery {
            $this->assertScope($scope);
            $now = $this->clock->now();
            $this->recoverExpired(scope: $scope, now: $now);
            $this->retireExpired(scope: $scope, now: $now);
            $query = $this->scoped($scope)
                ->whereIn('status', ['pending', 'retry'])
                ->where('next_attempt_at', '<=', $now)
                ->where('attempt', '<', $this->retry->maxAttempts())
                ->where('created_at', '>', $this->retry->horizonStart($now))
                ->where('expires_at', '>', $now)
                ->whereNull('lease_owner')
                ->oldest('next_attempt_at')->oldest()
                ->orderBy('id')
                ->limit(1);
            $this->lockClaimQuery($query);
            $row = $query->first();

            if ($row === null) {
                return null;
            }

            $attempt = TypedValue::integer(TypedValue::field(row: $row, name: 'attempt')) + 1;
            $leaseUntil = $now->add(new DateInterval("PT{$this->leaseSeconds}S"));
            $changed = $this->scoped($scope)
                ->where('id', TypedValue::text(TypedValue::field(row: $row, name: 'id'), strictString: true))
                ->where('status', TypedValue::text(TypedValue::field(row: $row, name: 'status'), strictString: true))
                ->where('attempt', TypedValue::integer(TypedValue::field(row: $row, name: 'attempt')))
                ->whereNull('lease_owner')
                ->update([
                    'status' => 'claimed',
                    'claim_token' => (string) Str::uuid7(),
                    'attempt' => $attempt,
                    'lease_owner' => $worker,
                    'lease_until' => $leaseUntil,
                    'last_error' => null,
                ]);

            if ($changed !== 1) {
                throw new RuntimeException('Webhook claim lost its compare-and-swap fence.');
            }

            $this->connection->table('sys_api_webhook_attempts')->insert([
                'id' => substr(hash('sha256', TypedValue::text(TypedValue::field(row: $row, name: 'id'), strictString: true).'|'.$attempt), 0, 32),
                'delivery_id' => TypedValue::field(row: $row, name: 'id'),
                'attempt' => $attempt,
                'lease_owner' => $worker,
                'started_at' => $now,
                'finished_at' => null,
                'outcome' => 'pending',
                'http_status' => null,
                'duration_ms' => null,
                'error_code' => null,
            ]);

            return $this->delivery($this->requiredRow(TypedValue::text(TypedValue::field(row: $row, name: 'id'), strictString: true)));
        }, $this->transactionAttempts());
    }

    /** @return list<string>|null */
    public function signingKeyRefs(DataScope $scope, WebhookDelivery $delivery): ?array
    {
        $this->assertScope($scope);

        return $this->connection->transaction(function () use ($scope, $delivery): ?array {
            $this->assertScope($scope);
            $now = $this->clock->now();
            $row = $this->scoped($scope)
                ->where('id', $delivery->id)
                ->where('status', 'claimed')
                ->where('claim_token', $delivery->claimToken)
                ->where('lease_owner', $delivery->leaseOwner)
                ->where('attempt', $delivery->attempt)
                ->where('lease_until', '>', $now)
                ->lockForUpdate()
                ->first();

            if ($row === null) {
                return null;
            }

            $subscription = $this->connection->table('sys_api_webhook_subscriptions')
                ->where(WebhookDeliveryScope::logical($scope))
                ->where('id', $delivery->subscriptionId)
                ->first();

            if ($subscription === null
                || TypedValue::text($subscription->status, strictString: true) !== 'active'
                || TypedValue::integer($subscription->revision) !== $delivery->subscriptionRevision
                || ! hash_equals(TypedValue::text($subscription->endpoint_url, strictString: true), $delivery->endpointSnapshot)
                || ! hash_equals(TypedValue::text($subscription->topic, strictString: true), $delivery->topic)
                || TypedValue::integer($subscription->topic_version) !== $delivery->topicVersion) {
                $this->rejectClaim(delivery: $delivery, error: WebhookFailureReason::EndpointChanged, now: $now);

                return null;
            }

            $decoded = JsonCanonical::decode(TypedValue::text($subscription->key_refs, strictString: true));

            if (! is_array($decoded) || ! array_is_list($decoded) || $decoded === [] || count($decoded) > 2
                || array_filter($decoded, is_string(...)) !== $decoded) {
                $this->rejectClaim(delivery: $delivery, error: WebhookFailureReason::SigningUnavailable, now: $now);

                return null;
            }

            return $decoded;
        }, $this->transactionAttempts());
    }

    public function startSending(DataScope $scope, WebhookDelivery $delivery, string $ticket): bool
    {
        return $this->connection->transaction(function () use ($scope, $delivery, $ticket): bool {
            $this->assertScope($scope);
            $now = $this->clock->now();
            $subscription = $this->connection->table('sys_api_webhook_subscriptions')
                ->where(WebhookDeliveryScope::logical($scope))
                ->where('id', $delivery->subscriptionId)->where('status', 'active')
                ->where('revision', $delivery->subscriptionRevision)->lockForUpdate()->first();

            if ($subscription === null) {
                $this->rejectClaim(delivery: $delivery, error: WebhookFailureReason::EndpointChanged, now: $now);

                return false;
            }

            return $this->scoped($scope)->where('id', $delivery->id)
                ->where('status', 'claimed')->where('claim_token', $delivery->claimToken)
                ->where('lease_until', '>', $now)->update([
                    'status' => 'sending',
                    'provider_ticket' => $ticket,
                    'lease_until' => $now->add(new DateInterval("PT{$this->leaseSeconds}S")),
                ]) === 1;
        });
    }

    public function quarantine(DataScope $scope, WebhookDelivery $delivery): void
    {
        $this->connection->transaction(function () use ($scope, $delivery): void {
            $this->assertScope($scope);
            $this->scoped($scope)->where('id', $delivery->id)->where('status', 'claimed')
                ->where('claim_token', $delivery->claimToken)
                ->where('lease_until', '>', $this->clock->now())->update([
                    'status' => 'quarantined', 'claim_token' => null, 'lease_owner' => null, 'lease_until' => null,
                ]);
        });
    }

    public function claimPrecededSend(ProviderEffectStatus $status): bool
    {
        ($this->receiptRecovery)()->assertReceipt($status, $this->connection);
        $row = $this->providerQuery(status: $status, linked: false)->first();

        if ($row === null || TypedValue::field(row: $row, name: 'provider_ticket') === $status->ticket->id || TypedValue::field(row: $row, name: 'claim_token') === $status->claimToken
            || ! in_array(TypedValue::field(row: $row, name: 'status'), ['claimed', 'retry', 'dead', 'quarantined'], true)) {
            return false;
        }
        $delivery = $this->delivery($row);

        return hash_equals($status->digest, WebhookWork::deliveryDigest($delivery))
            && WebhookWork::effect(scope: $status->ticket->scope, delivery: $delivery)->identity() === $status->effect->identity();
    }

    public function providerDelivery(ProviderEffectStatus $status): ?WebhookDelivery
    {
        ($this->receiptRecovery)()->assertReceipt($status, $this->connection);
        $row = $this->providerQuery($status)->first();

        if ($row === null) {
            return null;
        }
        $delivery = $this->delivery($row);

        return hash_equals($status->digest, WebhookWork::deliveryDigest($delivery))
            && WebhookWork::effect(scope: $status->ticket->scope, delivery: $delivery)->identity() === $status->effect->identity() ? $delivery : null;
    }

    public function project(ProviderEffectStatus $status): ?string
    {
        $observation = $status->observation;

        if ($observation === null || $observation->kind === ProviderObservationKind::Unknown) {
            return null;
        }

        return $this->connection->transaction(function () use ($status, $observation): ?string {
            $delivery = $this->providerDelivery($status);

            if ($delivery === null) {
                return $observation->kind === ProviderObservationKind::Absent && $this->claimPrecededSend($status)
                    ? $status->ownerRef : null;
            }

            if ($observation->kind === ProviderObservationKind::Absent && $delivery->attempt > $status->ticket->key->attempt) {
                return $status->ownerRef;
            }
            $now = $this->clock->now();
            $retryAt = $now->add(new DateInterval('PT5S'));
            $failure = $this->retry->budgetFailure(delivery: $delivery, instant: $retryAt);
            $next = match ($observation->kind) {
                ProviderObservationKind::Accepted, ProviderObservationKind::Confirmed => 'succeeded',
                ProviderObservationKind::Permanent => 'dead',
                ProviderObservationKind::Absent => $failure === null ? 'retry' : 'dead',
            };

            if ($delivery->status === $next && ($next !== 'succeeded' || $delivery->providerRef === $observation->reference)) {
                return $status->ownerRef;
            }

            $query = $this->providerQuery($status)->where('status', $delivery->status);

            if ($delivery->status === 'sending') {
                $query->where('claim_token', $status->claimToken)->where('lease_until', '<=', $now);
            } elseif ($delivery->status !== 'unknown') {
                return null;
            }

            $changed = $query->update([
                'status' => $next,
                'claim_token' => null,
                'lease_owner' => null,
                'lease_until' => null,
                'next_attempt_at' => $next === 'retry' ? $retryAt : $now,
                'finished_at' => $next === 'retry' ? null : $now,
                'last_error' => $next === 'dead' ? ($failure ?? WebhookFailureReason::AckUnknown)->value : null,
                'provider_ref' => $next === 'succeeded' ? $observation->reference : null,
            ]);

            if ($changed !== 1) {
                return null;
            }

            $this->connection->table('sys_api_webhook_attempts')->where('delivery_id', $delivery->id)
                ->where('attempt', $delivery->attempt)->whereIn('outcome', ['pending', 'unknown'])
                ->update(['finished_at' => $now, 'outcome' => $next]);

            return $status->ownerRef;
        }, $this->transactionAttempts());
    }

    private function providerQuery(ProviderEffectStatus $status, bool $linked = true): Builder
    {
        return $this->scoped($status->ticket->scope)->where('id', $status->ownerRef)
            ->when($linked, static fn (Builder $query) => $query->where('provider_ticket', $status->ticket->id))
            ->where('effect_key', $status->effect->effectKey);
    }

    public function observation(WebhookHttpResult $result): ProviderObservationKind
    {
        return $this->retry->observation($result);
    }

    public function finish(DataScope $scope, WebhookDelivery $delivery, WebhookHttpResult $result, bool $sent = false): bool
    {
        $this->assertScope($scope);

        if ($delivery->leaseOwner === null) {
            throw new InvalidArgumentException('Webhook finish requires a leased delivery.');
        }

        return $this->connection->transaction(function () use ($scope, $delivery, $result, $sent): bool {
            $this->assertScope($scope);
            $now = $this->clock->now();
            $row = $this->scoped($scope)
                ->where('id', $delivery->id)
                ->where('status', $sent ? 'sending' : 'claimed')
                ->where('claim_token', $delivery->claimToken)
                ->where('lease_owner', $delivery->leaseOwner)
                ->where('attempt', $delivery->attempt)
                ->where('lease_until', '>', $now)
                ->lockForUpdate()
                ->first();

            if ($row === null) {
                return false;
            }

            $current = $this->delivery($row);
            $decision = $this->retry->decide(delivery: $current, result: $result, now: $now);

            if ($sent && $this->retry->observation($result) === ProviderObservationKind::Unknown) {
                $decision = ['status' => 'unknown', 'next' => $now, 'error' => WebhookFailureReason::AckUnknown];
            }
            $terminal = in_array($decision['status'], ['succeeded', 'dead'], true);
            $changed = $this->scoped($scope)
                ->where('id', $delivery->id)
                ->where('status', $sent ? 'sending' : 'claimed')
                ->where('claim_token', $delivery->claimToken)
                ->where('lease_owner', $delivery->leaseOwner)
                ->where('attempt', $delivery->attempt)
                ->where('lease_until', '>', $now)
                ->update([
                    'status' => $decision['status'],
                    'lease_owner' => null,
                    'claim_token' => null,
                    'provider_ref' => $decision['status'] === 'succeeded' ? ($result->providerRef ?? $delivery->effectKey) : null,
                    'lease_until' => null,
                    'next_attempt_at' => $decision['next'],
                    'finished_at' => $terminal ? $now : null,
                    'last_error' => $decision['error']?->value,
                ]);

            if ($changed !== 1) {
                return false;
            }

            $this->finishAttempt(delivery: $delivery, result: $result, outcome: $decision['status'], error: $decision['error'], now: $now);

            if ($result->status === 410 && $decision['error'] === WebhookFailureReason::EndpointGone) {
                $this->disableGoneSubscription(delivery: $delivery, now: $now);
            }

            return true;
        }, $this->transactionAttempts());
    }

    private function assertScope(DataScope $scope): void
    {
        $this->contexts->assert(scope: $scope, connection: $this->connection);
    }

    private function scoped(DataScope $scope): Builder
    {
        return WebhookDeliveryScope::constrain(query: $this->connection->table(self::Table), scope: $scope);
    }

    private function retireExpired(DataScope $scope, DateTimeImmutable $now): void
    {
        $query = $this->scoped($scope)->whereIn('status', ['pending', 'retry'])
            ->where(function (Builder $conditions) use ($now): void {
                $conditions->where('attempt', '>=', $this->retry->maxAttempts())
                    ->orWhere('created_at', '<=', $this->retry->horizonStart($now))
                    ->orWhere('expires_at', '<=', $now);
            })
            ->orderBy('id')->limit(100);
        $this->lockClaimQuery($query);

        foreach ($query->get() as $row) {
            $reason = TypedValue::integer(TypedValue::field(row: $row, name: 'attempt')) >= $this->retry->maxAttempts()
                ? WebhookFailureReason::RetryExhausted : WebhookFailureReason::RetryHorizonExhausted;
            $this->scoped($scope)->where('id', TypedValue::field(row: $row, name: 'id'))->where('status', TypedValue::field(row: $row, name: 'status'))->update([
                'status' => 'dead', 'finished_at' => $now, 'last_error' => $reason->value,
            ]);
        }
    }

    private function recoverExpired(DataScope $scope, DateTimeImmutable $now): void
    {
        $query = $this->scoped($scope)
            ->whereIn('status', ['claimed', 'sending'])
            ->where('lease_until', '<=', $now)
            ->orderBy('id')->limit(100);
        $this->lockClaimQuery($query);

        foreach ($query->get() as $row) {
            $delivery = $this->delivery($row);
            $failure = $this->retry->budgetFailure(delivery: $delivery, instant: $now);
            $unknown = $delivery->status === 'sending';
            $dead = ! $unknown && $failure !== null;
            $error = $unknown ? WebhookFailureReason::AckUnknown : ($failure ?? WebhookFailureReason::NetworkFailure);
            $this->connection->table('sys_api_webhook_attempts')
                ->where('delivery_id', $delivery->id)
                ->where('attempt', $delivery->attempt)
                ->where('lease_owner', $delivery->leaseOwner)
                ->where('outcome', 'pending')
                ->update([
                    'finished_at' => $now,
                    'outcome' => $unknown ? 'unknown' : ($dead ? 'dead' : 'retry'),
                    'error_code' => $error->value,
                ]);
            $this->scoped($scope)
                ->where('id', $delivery->id)
                ->where('status', $delivery->status)
                ->where('claim_token', $delivery->claimToken)
                ->where('lease_owner', $delivery->leaseOwner)
                ->where('attempt', $delivery->attempt)
                ->where('lease_until', '<=', $now)
                ->update([
                    'status' => $unknown ? 'unknown' : ($dead ? 'dead' : 'retry'),
                    'claim_token' => null,
                    'lease_owner' => null,
                    'lease_until' => null,
                    'next_attempt_at' => $now,
                    'finished_at' => $dead ? $now : null,
                    'last_error' => $error->value,
                ]);
        }
    }

    private function rejectClaim(WebhookDelivery $delivery, WebhookFailureReason $error, DateTimeImmutable $now): void
    {
        $changed = $this->connection->table(self::Table)
            ->where('id', $delivery->id)
            ->where('status', 'claimed')
            ->where('claim_token', $delivery->claimToken)
            ->where('lease_owner', $delivery->leaseOwner)
            ->where('attempt', $delivery->attempt)
            ->where('lease_until', '>', $now)
            ->update([
                'status' => 'dead',
                'lease_owner' => null,
                'claim_token' => null,
                'lease_until' => null,
                'finished_at' => $now,
                'last_error' => $error->value,
            ]);

        if ($changed !== 1) {
            return;
        }
        $this->connection->table('sys_api_webhook_attempts')
            ->where('delivery_id', $delivery->id)
            ->where('attempt', $delivery->attempt)
            ->where('lease_owner', $delivery->leaseOwner)
            ->where('outcome', 'pending')
            ->update([
                'finished_at' => $now,
                'outcome' => 'dead',
                'error_code' => $error->value,
            ]);
    }

    private function finishAttempt(
        WebhookDelivery $delivery,
        WebhookHttpResult $result,
        string $outcome,
        ?WebhookFailureReason $error,
        DateTimeImmutable $now,
    ): void {
        $this->connection->table('sys_api_webhook_attempts')
            ->where('delivery_id', $delivery->id)
            ->where('attempt', $delivery->attempt)
            ->where('lease_owner', $delivery->leaseOwner)
            ->where('outcome', 'pending')
            ->update([
                'finished_at' => $now,
                'outcome' => $outcome,
                'http_status' => $result->status,
                'duration_ms' => $result->durationMs,
                'error_code' => $error?->value,
            ]);
    }

    private function disableGoneSubscription(WebhookDelivery $delivery, DateTimeImmutable $now): void
    {
        $this->connection->table('sys_api_webhook_subscriptions')
            ->where('id', $delivery->subscriptionId)
            ->where('status', 'active')
            ->update([
                'status' => 'disabled',
                'revision' => $this->connection->raw('revision + 1'),
                'updated_at' => $now,
            ]);
        $this->connection->table(self::Table)
            ->where('subscription_id', $delivery->subscriptionId)
            ->whereIn('status', ['pending', 'retry'])
            ->update([
                'status' => 'dead',
                'finished_at' => $now,
                'last_error' => WebhookFailureReason::EndpointGone->value,
            ]);
    }

    private function lockClaimQuery(Builder $query): void
    {
        if ($this->connection->getDriverName() === 'pgsql') {
            $query->lock('for update skip locked');

            return;
        }

        $query->lockForUpdate();
    }

    private function requiredRow(string $id): object
    {
        return $this->connection->table(self::Table)->where('id', $id)->first()
            ?? throw new RuntimeException('Webhook delivery disappeared during a locked transition.');
    }

    private function assertIdentifier(string $value, string $name): void
    {
        if ($value === '' || strlen($value) > 64 || preg_match('/[\x00-\x1f\x7f]/', $value) === 1) {
            throw new InvalidArgumentException("Webhook {$name} is invalid.");
        }
    }

    /** @return int<1, 3> */
    private function transactionAttempts(): int
    {
        return $this->connection->getDriverName() === 'pgsql' ? 3 : 1;
    }

    private function delivery(object $row): WebhookDelivery
    {
        $decodedScope = JsonCanonical::decode(TypedValue::text(TypedValue::field(row: $row, name: 'scope'), strictString: true));

        if (! is_array($decodedScope)) {
            throw new RuntimeException('Stored webhook scope must be an object.');
        }
        $scope = [];
        foreach ($decodedScope as $key => $value) {
            if (! is_string($key) || (! is_scalar($value) && $value !== null)) {
                throw new RuntimeException('Stored webhook scope must contain named scalar fields.');
            }
            $scope[$key] = $value;
        }

        return new WebhookDelivery(
            id: TypedValue::text(TypedValue::field(row: $row, name: 'id'), strictString: true),
            subscriptionId: TypedValue::text(TypedValue::field(row: $row, name: 'subscription_id'), strictString: true),
            subscriptionRevision: TypedValue::integer(TypedValue::field(row: $row, name: 'subscription_revision')),
            eventId: TypedValue::text(TypedValue::field(row: $row, name: 'event_id'), strictString: true),
            topic: TypedValue::text(TypedValue::field(row: $row, name: 'topic'), strictString: true),
            topicVersion: TypedValue::integer(TypedValue::field(row: $row, name: 'topic_version')),
            major: TypedValue::text(TypedValue::field(row: $row, name: 'major'), strictString: true),
            endpointSnapshot: TypedValue::text(TypedValue::field(row: $row, name: 'endpoint_snapshot'), strictString: true),
            scope: $scope,
            body: TypedValue::text(TypedValue::field(row: $row, name: 'body'), strictString: true),
            bodyHash: TypedValue::text(TypedValue::field(row: $row, name: 'body_hash'), strictString: true),
            status: TypedValue::text(TypedValue::field(row: $row, name: 'status'), strictString: true),
            attempt: TypedValue::integer(TypedValue::field(row: $row, name: 'attempt')),
            replayCount: TypedValue::integer(TypedValue::field(row: $row, name: 'replay_count')),
            leaseOwner: TypedValue::field(row: $row, name: 'lease_owner') !== null ? TypedValue::text(TypedValue::field(row: $row, name: 'lease_owner'), strictString: true) : null,
            leaseUntil: TypedValue::field(row: $row, name: 'lease_until') !== null ? $this->instant(TypedValue::field(row: $row, name: 'lease_until')) : null,
            nextAttemptAt: $this->instant(TypedValue::field(row: $row, name: 'next_attempt_at')),
            createdAt: $this->instant(TypedValue::field(row: $row, name: 'created_at')),
            finishedAt: TypedValue::field(row: $row, name: 'finished_at') !== null ? $this->instant(TypedValue::field(row: $row, name: 'finished_at')) : null,
            expiresAt: $this->instant(TypedValue::field(row: $row, name: 'expires_at')),
            effectKey: TypedValue::text(TypedValue::field(row: $row, name: 'effect_key'), strictString: true),
            scopeSeal: TypedValue::text(TypedValue::field(row: $row, name: 'scope_seal'), strictString: true),
            claimToken: TypedValue::field(row: $row, name: 'claim_token') === null ? null : TypedValue::text(TypedValue::field(row: $row, name: 'claim_token'), strictString: true),
            providerTicket: TypedValue::field(row: $row, name: 'provider_ticket') === null ? null : TypedValue::text(TypedValue::field(row: $row, name: 'provider_ticket'), strictString: true),
            providerRef: TypedValue::field(row: $row, name: 'provider_ref') === null ? null : TypedValue::text(TypedValue::field(row: $row, name: 'provider_ref'), strictString: true),
            replayOf: TypedValue::field(row: $row, name: 'replay_of') === null ? null : TypedValue::text(TypedValue::field(row: $row, name: 'replay_of'), strictString: true),
            eventSource: TypedValue::text(TypedValue::field(row: $row, name: 'event_source'), strictString: true),
            replayId: TypedValue::text(TypedValue::field(row: $row, name: 'replay_id'), strictString: true),
            lastError: TypedValue::field(row: $row, name: 'last_error') !== null ? TypedValue::text(TypedValue::field(row: $row, name: 'last_error'), strictString: true) : null,
        );
    }

    private function instant(mixed $value): DateTimeImmutable
    {
        if ($value instanceof DateTimeImmutable) {
            return $value;
        }

        if ($value instanceof DateTimeInterface) {
            return DateTimeImmutable::createFromInterface($value);
        }

        return new DateTimeImmutable(TypedValue::text($value, strictString: true));
    }
}
