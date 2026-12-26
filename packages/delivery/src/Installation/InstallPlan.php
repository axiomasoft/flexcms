<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Installation;

use CoreX\Context\Data\PhysicalBinding;
use FlexCMS\Delivery\Trust\CanonicalJson as Json;
use Illuminate\Support\Facades\DB;

final readonly class InstallPlan
{
    public string $installation;

    public string $site;

    public string $account;

    public PhysicalBinding $binding;

    public string $operation;

    public string $digest;

    /** @param array<string, array{planDigest: string, state: string}> $schemas */
    public function __construct(public InstallIntent $intent, public array $schemas)
    {
        $s = $intent->state;
        $this->installation = $id = Host::id('installation', $s->installationId);
        $this->operation = Host::id('operation', $s->operationId);
        $this->site = Host::id('site', $id);
        $this->account = Host::id('account', $id);
        $this->digest = hash_hmac('sha256', Json::encode([
            $s->installationId, $s->activationId, $s->operationId, $s->intentHash, $s->configDigest,
            $s->postconditionDigest, $s->verifiedTreeDigest, $s->installPubKey, $s->appDbIdentity, $s->controlDbIdentity,
            $intent->runtime, $intent->password, array_column($schemas, 'planDigest'),
        ]), $intent->key);
        InstallFailure::check($s->stage1CommitToken === null || hash_equals($this->digest, $s->stage1CommitToken), 'commit_token');
        $this->binding = new PhysicalBinding(Host::id('deployment', $id), Host::id('binding', $id), 1,
            Host::id('incarnation', $id), hash('sha256', 'epoch/'.$this->digest));
    }

    public function boundary(string $point): void
    {
        $this->assertLocks();
        event('installation.boundary', [$point]);
    }

    public function assertLocks(): void
    {
        InstallIntent::lock($this->intent->location);
        foreach (PlanInstall::CONNECTIONS as $name) {
            $db = DB::connection('runtime_'.$name);
            InstallFailure::check($db->transactionLevel() === 1 && $db->getPdo()->inTransaction()
                && (bool) $db->scalar("select exists(select from pg_locks where pid=pg_backend_pid() and locktype='advisory'
                    and granted and mode='ExclusiveLock' and objid=hashtext(?)::oid)", [PlanInstall::LOCK]), 'install_lock_lost');
        }
    }
}
