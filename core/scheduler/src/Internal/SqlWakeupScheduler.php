<?php

declare(strict_types=1);

namespace Flex\Scheduler\Internal;

use DateTimeImmutable;
use Flex\Foundation\Context\Contracts\CurrentWorkScope;
use Flex\Foundation\Context\Contracts\StoredWorkIssuer;
use Flex\Foundation\Context\Contracts\WorkScopeRunner;
use Flex\Foundation\Context\Data\TenantContext;
use Flex\Foundation\Data\Data\DataScope;
use Flex\Foundation\Foundation\Laravel\ReferenceWrites;
use Flex\Foundation\Scheduling\Contracts\WakeupReader;
use Flex\Foundation\Scheduling\Contracts\WakeupScheduleHint;
use Flex\Foundation\Scheduling\Contracts\WakeupScheduler;
use Flex\Foundation\Scheduling\Data\CancelResult;
use Flex\Foundation\Scheduling\Data\ScheduledWakeup;
use Flex\Foundation\Scheduling\Data\ScheduleResult;
use Flex\Foundation\Scheduling\Data\WakeupIdentity;
use Flex\Foundation\Scheduling\Data\WakeupRequest;
use Flex\Kernel\Support\TypedValue;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;
use Packman\Attributes\Internal;
use Psr\Clock\ClockInterface;
use RuntimeException;

#[Internal]
final readonly class SqlWakeupScheduler implements WakeupReader, WakeupScheduler
{
    /** @param list<WakeupScheduleHint> $hints */
    public function __construct(
        private DatabaseManager $databases,
        private CurrentWorkScope $current,
        private WorkScopeRunner $runner,
        private StoredWorkIssuer $issuer,
        private WakeupInput $input,
        private WakeupHandlerRegistry $handlers,
        private array $hints,
        private ClockInterface $clock,
    ) {}

    public function schedule(WakeupRequest $request): ScheduleResult
    {
        $this->current->assert($request->scope);

        return $this->runner->run(scope: $request->scope, work: function (TenantContext $context) use ($request): ScheduleResult {
            $db = $this->databases->connection();
            $this->current->assert(scope: $request->scope, connection: $db);

            return $db->transaction(fn (): ScheduleResult => $this->store(db: $db, context: $context, request: $request));
        });
    }

    private function store(Connection $db, TenantContext $context, WakeupRequest $request): ScheduleResult
    {
        $definition = $this->handlers->definition($request->kind);
        ReferenceWrites::enlist(connection: $db, scope: $request->scope, producer: 'flexcms/scheduler', kind: 'wakeup', witness: ['handler' => $request->kind, 'version' => $request->handlerVersion]);
        $data = WakeupInput::payload($request->payload);
        $digest = $this->input->digest(request: $request, data: $data);
        $identity = WakeupInput::identity(db: $db, scope: $request->scope, kind: $request->kind, key: $request->requestKey);

        $existing = $identity->first(['id', 'request_digest']);

        if ($existing !== null) {
            return $this->replay(existing: $existing, request: $request, digest: $digest);
        }

        if ($definition === null || $definition->version !== $request->handlerVersion) {
            throw new RuntimeException("Wakeup handler [{$request->kind}] at version [{$request->handlerVersion}] is not registered.");
        }
        $id = (string) Str::uuid7();
        $now = WakeupInput::time($this->clock->now());
        $row = [
            'id' => $id,
            'account_id' => $request->scope->accountId,
            'account_incarnation' => $request->scope->accountIncarnation,
            'workspace_scope_key' => WakeupInput::workspace($request->scope),
            'data_scope' => json_encode($this->input->scope($request->scope), JSON_THROW_ON_ERROR),
            'scope_seal' => $this->issuer->issue(scope: $request->scope, owner: WakeupInput::PROOF_OWNER, reference: WakeupInput::proofReference(id: $id, digest: $digest))->seal,
            'kind' => $request->kind,
            'request_key' => $request->requestKey,
            'request_digest' => $digest,
            'fire_at' => WakeupInput::time($request->fireAt),
            'window_start' => $request->window === null ? null : WakeupInput::time($request->window->start),
            'window_end' => $request->window === null ? null : WakeupInput::time($request->window->end),
            'period' => $request->window?->period,
            'payload' => json_encode($this->handlers->envelope(definition: $definition, data: $data), JSON_THROW_ON_ERROR),
            'status' => 'pending',
            'generation' => 0,
            'attempt' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ];
        $inserted = $db->table('sys_wakeup_requests')->insertOrIgnoreReturning(
            $row, ['id'], ['account_id', 'account_incarnation', 'workspace_scope_key', 'kind', 'request_key'],
        );

        if ($inserted->isEmpty()) {
            return $this->replay(existing: $identity->firstOrFail(['id', 'request_digest']), request: $request, digest: $digest);
        }

        $db->afterCommit(fn () => $this->dispatchHints(context: $context, fireAt: $request->fireAt));

        return new ScheduleResult(status: 'created', requestKey: $request->requestKey, id: $id);
    }

    private function replay(object $existing, WakeupRequest $request, string $digest): ScheduleResult
    {
        if (! hash_equals(TypedValue::text(TypedValue::field(row: $existing, name: 'request_digest')), $digest)) {
            return new ScheduleResult(status: 'conflict', requestKey: $request->requestKey);
        }

        return new ScheduleResult(status: 'existing', requestKey: $request->requestKey, id: TypedValue::text(TypedValue::field(row: $existing, name: 'id')));
    }

    public function cancel(DataScope $scope, WakeupIdentity $identity): CancelResult
    {
        $this->current->assert($scope);

        return $this->runner->run(scope: $scope, work: function () use ($scope, $identity): CancelResult {
            $db = $this->databases->connection();
            $this->current->assert(scope: $scope, connection: $db);

            return $db->transaction(function () use ($db, $scope, $identity): CancelResult {
                $query = WakeupInput::identity(db: $db, scope: $scope, kind: $identity->kind, key: $identity->requestKey);
                $row = $query->lockForUpdate()->first();

                if ($row === null) {
                    return new CancelResult('not-found');
                }
                $stored = TypedValue::map(json_decode(TypedValue::text($row->data_scope), true, flags: JSON_THROW_ON_ERROR));
                ksort($stored, SORT_STRING);

                if ($this->input->scope($scope) !== $stored) {
                    return new CancelResult('not-found');
                }
                $status = match ($row->status) {
                    'pending', 'retry-scheduled' => 'cancelled',
                    'running', 'cancel-requested' => 'cancel-requested',
                    default => 'already-'.TypedValue::text($row->status),
                };

                if ($status === 'cancelled' || $status === 'cancel-requested') {
                    $query->update(['status' => $status, 'updated_at' => WakeupInput::time($this->clock->now())]);
                }

                return new CancelResult($status);
            });
        });
    }

    /**
     * @param  list<string>  $kinds
     * @return list<ScheduledWakeup>
     */
    public function listPending(DataScope $scope, array $kinds, int $limit = 100): array
    {
        if ($kinds === [] || $limit < 1) {
            return [];
        }

        $capped = min($limit, 500);
        $this->current->assert($scope);

        return $this->runner->run(scope: $scope, work: function () use ($scope, $kinds, $capped): array {
            $db = $this->databases->connection();
            $this->current->assert(scope: $scope, connection: $db);

            $expectedScope = $this->input->scope($scope);
            $items = [];
            $cursorFireAt = null;
            $cursorId = null;
            $batchSize = max(100, min($capped * 2, 500));

            while (count($items) < $capped) {
                $query = $db->table('sys_wakeup_requests')
                    ->where('account_id', $scope->accountId)
                    ->where('account_incarnation', $scope->accountIncarnation)
                    ->where('workspace_scope_key', WakeupInput::workspace($scope))
                    ->whereIn('kind', $kinds)
                    ->whereIn('status', ['pending', 'retry-scheduled']);

                if ($cursorFireAt !== null) {
                    $query->where(static function (Builder $nested) use ($cursorFireAt, $cursorId): void {
                        $nested->where('fire_at', '>', $cursorFireAt)
                            ->orWhere(static function (Builder $tie) use ($cursorFireAt, $cursorId): void {
                                $tie->where('fire_at', '=', $cursorFireAt)
                                    ->where('id', '>', $cursorId);
                            });
                    });
                }

                $rows = $query->orderBy('fire_at')
                    ->orderBy('id')
                    ->limit($batchSize)
                    ->get(['id', 'kind', 'request_key', 'fire_at', 'status', 'data_scope', 'payload']);

                if ($rows->isEmpty()) {
                    break;
                }

                foreach ($rows as $row) {
                    $cursorFireAt = TypedValue::text($row->fire_at);
                    $cursorId = TypedValue::text($row->id);

                    $stored = TypedValue::map(json_decode(TypedValue::text($row->data_scope), true, flags: JSON_THROW_ON_ERROR));
                    ksort($stored, SORT_STRING);
                    if ($stored !== $expectedScope) {
                        continue;
                    }

                    $decoded = json_decode(TypedValue::text($row->payload), true, flags: JSON_THROW_ON_ERROR);
                    $data = is_array($decoded) && is_array($decoded['data'] ?? null)
                        ? TypedValue::map($decoded['data'])
                        : [];

                    $items[] = new ScheduledWakeup(
                        id: $cursorId,
                        kind: TypedValue::text($row->kind),
                        requestKey: TypedValue::text($row->request_key),
                        fireAt: WakeupInput::instant($row->fire_at),
                        status: TypedValue::text($row->status),
                        payload: $data,
                    );

                    if (count($items) >= $capped) {
                        break;
                    }
                }

                if ($rows->count() < $batchSize) {
                    break;
                }
            }

            return $items;
        });
    }

    private function dispatchHints(TenantContext $context, DateTimeImmutable $fireAt): void
    {
        foreach ($this->hints as $hint) {
            $hint->scheduled(context: $context, fireAt: $fireAt);
        }
    }
}
