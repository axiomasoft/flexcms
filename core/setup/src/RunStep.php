<?php

declare(strict_types=1);

namespace Flex\Setup;

use Closure;
use Flex\Foundation\Context\Contracts\CurrentWorkScope;
use Flex\Foundation\Context\Contracts\DataScopeFactory;
use Flex\Foundation\Context\Contracts\TenantContextResolver;
use Flex\Foundation\Context\Contracts\WorkScopeRunner;
use Flex\Identity\AzGuard\AdminOwnerGrant;
use Flex\Setup\InstallFailure as Guard;
use Flex\Trust\Verify\CanonicalJson as Json;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Psr\Clock\ClockInterface;

/** Only an ordered prefix of the selected operation is resumable. */
final readonly class RunStep
{
    public function __construct(
        private DatabaseManager $database,
        private InstallationMarker $marker,
        private ClockInterface $clock,
        private DataScopeFactory $scopes,
        private TenantContextResolver $tenants,
        private WorkScopeRunner $runner,
        private CurrentWorkScope $current,
        private AdminOwnerGrant $owners,
    ) {}

    /** @return array<string, array<string, mixed>|null> */
    public function history(InstallPlan $plan): array
    {
        $records = $this->database->connection()->table('stp_steps')->useWritePdo()->get();
        $rows = $records->keyBy('step');
        Guard::check($rows->count() === $records->count(), 'duplicate_step');
        $done = [];
        foreach (Step::cases() as $index => $step) {
            $key = $step->key($plan);
            $stepKey = is_string($key['step']) ? $key['step'] : '';
            $row = $rows->get($stepKey);
            if (! is_object($row)) {
                break;
            }
            foreach ($key as $field => $value) {
                Guard::check($value === $row->{$field}, 'stale_step');
            }
            if ($row->stage === 'running' && $step === Step::Module && $rows->count() === $index + 1) {
                $done[$step->value] = null;
                break;
            }
            Guard::check($row->stage === 'done' && $row->error_code === null && is_string($row->result_refs ?? null), 'step_state');
            $refs = Json::decodeStrict($row->result_refs);
            Guard::check(is_array($refs) && $refs !== [] && Json::digest($refs) === $row->postcondition_digest, 'step_digest');
            /** @var array<string, mixed> $refs */
            $done[$step->value] = $refs;
        }
        $store = $plan->intent->receipt->profile === 'store';
        $tail = $store ? $rows->pull('storefront.v1') : null;
        Guard::check(count($done) === $rows->count() && (! $store || ! isset($done['page']) || $tail !== null), 'step_order');
        if ($tail !== null) {
            Guard::check(isset($done['role']) && $tail->installation_id === $plan->installation
                && $tail->site_id === $plan->site && $tail->operation_id === $plan->operation
                && $tail->attempt === 1 && $tail->stage === 'done' && $tail->error_code === null
                && $tail->input_hash === hash('sha256', $plan->digest.'/storefront.v1')
                && is_string($tail->result_refs ?? null)
                && $tail->postcondition_digest === Json::digest(Json::decodeStrict($tail->result_refs)), 'stale_step');
        }
        if ($done === []) {
            $this->marker->assertAbsent();
        } else {
            $this->verify($done[Step::Marker->value], $this->marker->verify($plan));
        }

        return $done;
    }

    /**
     * @param  array<string, mixed>  $saved
     * @param  array<string, mixed>  $actual
     */
    private function verify(array $saved, array $actual): void
    {
        Guard::check(Json::encode($saved) === Json::encode($actual), 'postcondition');
    }

    /**
     * @param  Closure(): mixed  $effect
     * @param  Closure(): array<string, mixed>  $verify
     * @return array<string, mixed>
     */
    public function handle(InstallPlan $plan, Step $step, Closure $effect, Closure $verify): array
    {
        $name = $step->value;
        $history = $this->history($plan);
        if (isset($history[$name])) {
            $this->verify($history[$name], $verify());

            return $history[$name];
        }
        $started = array_key_exists($name, $history);
        Guard::check(Step::cases()[count($history) - (int) $started] === $step, 'step_order');
        $plan->boundary("before.$name");
        if ($step === Step::Module) {
            if (! $started) {
                $this->transaction($plan, $step, function (Connection $db) use ($plan, $step): void {
                    $db->table('stp_steps')->insert($step->key($plan) + ['stage' => 'running', 'updated_at' => $this->clock->now()]);
                });
                $plan->boundary('intent.module');
            }
            $effect();
            $plan->boundary("effect.$name");
        } elseif ($step === Step::Route) {
            $effect();
        }
        $this->transaction($plan, $step, function (Connection $db) use ($plan, $step, $name, $effect, $verify): void {
            if (! in_array($step, [Step::Route, Step::Module], true)) {
                $effect();
                $plan->boundary("effect.$name");
            }
            $refs = $verify();
            $key = $step->key($plan);
            $values = ['stage' => 'done', 'result_refs' => Json::encode($refs),
                'postcondition_digest' => Json::digest($refs), 'updated_at' => $this->clock->now()];
            if ($step === Step::Module) {
                Guard::check($db->table('stp_steps')->where($key)->where('stage', 'running')->update($values) === 1, 'step_state');
            } else {
                $db->table('stp_steps')->insert($key + $values);
            }
            $plan->boundary("saved.$name");
        });
        // Verify committed state through a fresh PDO. Keeping the Connection
        // object also keeps scoped repositories on this same physical owner.
        $this->database->reconnect();
        $refs = $this->history($plan)[$name] ?? null;
        Guard::check(is_array($refs), 'postcondition');
        $this->verify($refs, $verify());
        $plan->boundary("after.$name");

        return $refs;
    }

    /**
     * @param  Closure(Connection): void  $write
     */
    private function transaction(InstallPlan $plan, Step $step, Closure $write): void
    {
        $db = $this->database->connection();
        Guard::check($db->transactionLevel() === 0, 'nested_transaction');
        $work = function (Connection $active) use ($step, $plan, $write, $db): void {
            Guard::check($active === $db, 'split_connection');
            $this->writeStep($active, $plan, $step, $write);
        };

        // Grant mutations and their postconditions must share the panel lock. A
        // normal host transaction only permits reads while grants are untouched.
        if ($step === Step::Role) {
            $this->owners->transaction($work);

            return;
        }

        $db->transaction($work);
    }

    /** @param Closure(Connection): void $write */
    private function writeStep(Connection $db, InstallPlan $plan, Step $step, Closure $write): void
    {
        Guard::check($this->database->connection() === $db, 'split_connection');
        $pdo = $db->getPdo();
        $pid = $db->scalar('select pg_backend_pid()', [], false);
        $check = function () use ($db, $pdo, $pid): void {
            if ($this->database->connection() !== $db) {
                $connName = $db->getName();
                if ($connName !== null) {
                    $this->database->setDefaultConnection($connName);
                }
                throw new Guard('split_connection');
            }
            Guard::check($db->getPdo() === $pdo && $db->transactionLevel() === 1
                && $pdo->inTransaction() && $db->scalar('select pg_backend_pid()', [], false) === $pid, 'split_connection');
        };
        if (in_array($step, [Step::Marker, Step::Route, Step::Site, Step::Admin, Step::Ready], true)) {
            $check();
            $write($db);
        } else {
            $scope = $this->scopes->forCurrentPrincipal($this->tenants->current());
            $this->runner->run($scope, function () use ($scope, $db, $write, $check): void {
                $this->current->assert($scope, $db);
                $check();
                $write($db);
                $check();
            });
        }
        $check();
        $plan->assertLocks();
    }
}
