<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Installation;

use Closure;
use CoreX\Context\Contracts\CurrentWorkScope;
use CoreX\Context\Contracts\DataScopeFactory;
use CoreX\Context\Contracts\TenantContextResolver;
use CoreX\Context\Contracts\WorkScopeRunner;
use FlexCMS\Delivery\Installation\InstallFailure as Guard;
use FlexCMS\Delivery\Trust\CanonicalJson as Json;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

/** Only an ordered prefix of the selected operation is resumable. */
final class RunStep
{
    /** @return array<string, array<string, mixed>|null> */
    public function history(InstallPlan $plan): array
    {
        $rows = DB::table('dlv_steps')->get()->keyBy('step');
        Guard::check($rows->count() === DB::table('dlv_steps')->count(), 'duplicate_step');
        $done = [];
        foreach (Step::cases() as $index => $step) {
            $key = $step->key($plan);
            $stepKey = is_string($key['step']) ? $key['step'] : '';
            $row = $rows->get($stepKey);
            if (! is_object($row)) {
                break;
            }
            foreach ($key as $field => $value) {
                Guard::check($value === $row->$field, 'stale_step');
            }
            if ($row->stage === 'started' && $step === Step::Module && $rows->count() === $index + 1) {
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
            Guard::check(! DB::table('dlv_installations')->exists() && ! DB::table('dlv_receipts')->exists(), 'foreign_marker');
        } else {
            $this->verify($done[Step::Marker->value], app(InstallationMarker::class)->verify($plan));
        }
        foreach (['sit_sites' => Step::Site, 'sit_domains' => Step::Site, 'sit_users' => Step::Admin,
            'mod_modules' => Step::Module, 'aut_roles' => Step::Role, 'aut_role_assignments' => Step::Role,
            'aut_role_matrix' => Step::Role] as $table => $step) {
            Guard::check(array_key_exists($step->value, $done) || ! DB::table($table)->exists(), 'unowned_effect');
        }
        Guard::check(! DB::table('aut_direct_grants')->exists(), 'unowned_effect');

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
                    $db->table('dlv_steps')->insert($step->key($plan) + ['stage' => 'started', 'updated_at' => now()]);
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
                'postcondition_digest' => Json::digest($refs), 'updated_at' => now()];
            if ($step === Step::Module) {
                Guard::check($db->table('dlv_steps')->where($key)->where('stage', 'started')->update($values) === 1, 'step_state');
            } else {
                $db->table('dlv_steps')->insert($key + $values);
            }
            $plan->boundary("saved.$name");
        });
        DB::purge();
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
        $db = DB::connection();
        Guard::check($db->transactionLevel() === 0, 'nested_transaction');
        $db->transaction(function (Connection $db) use ($step, $plan, $write): void {
            $pdo = $db->getPdo();
            $pid = $db->scalar('select pg_backend_pid()', [], false);
            $check = static function () use ($db, $pdo, $pid): void {
                if (DB::connection() !== $db) {
                    $connName = $db->getName();
                    if ($connName !== null) {
                        DB::setDefaultConnection($connName);
                    }
                    throw new Guard('split_connection');
                }
                Guard::check($db->getPdo() === $pdo && $db->transactionLevel() === 1
                    && $pdo->inTransaction() && $db->scalar('select pg_backend_pid()', [], false) === $pid, 'split_connection');
            };
            if (in_array($step, [Step::Marker, Step::Route, Step::Ready], true)) {
                $write($db);
            } else {
                $scope = app(DataScopeFactory::class)->forCurrentPrincipal(app(TenantContextResolver::class)->current());
                app(WorkScopeRunner::class)->run($scope, function () use ($scope, $db, $write, $check): void {
                    app(CurrentWorkScope::class)->assert($scope, $db);
                    $check();
                    $write($db);
                    $check();
                });
            }
            $check();
            $plan->assertLocks();
        });
    }
}
