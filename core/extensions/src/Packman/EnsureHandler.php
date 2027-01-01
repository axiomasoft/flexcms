<?php

declare(strict_types=1);

namespace Flex\Extensions\Packman;

use Flex\Extensions\ClaimRequest;
use Flex\Extensions\Data\PackageLease;
use Flex\Extensions\Exceptions\ExtensionException;
use Flex\Foundation\Context\Contracts\TenantContextResolver;
use Illuminate\Database\ConnectionInterface;
use Packman\Modules\Contracts\Lifecycle\ModuleActivationGate;
use Packman\Modules\Contracts\Lifecycle\ModuleLifecycle;
use Packman\Modules\Enums\Lifecycle\ModuleState;

final readonly class EnsureHandler
{
    public function __construct(
        private ClaimRequest $leases,
        private ModuleLifecycle $lifecycle,
        private TenantContextResolver $contexts,
        private HandlerPolicy $policy,
        private ModuleActivationGate $gate,
        private ActivationWorker $worker,
    ) {}

    public function handle(PackageLease $claim, ConnectionInterface $conn): void
    {
        $renewAt = microtime(true) + ClaimRequest::HEARTBEAT_INTERVAL_SECONDS;
        while (! (bool) ($conn->selectOne("select pg_try_advisory_lock(hashtext('extensions.handler')) as acquired", [], false)->acquired ?? false)) {
            usleep(100000);
            if (microtime(true) >= $renewAt) {
                $this->leases->renew($claim, $conn);
                $renewAt = microtime(true) + ClaimRequest::HEARTBEAT_INTERVAL_SECONDS;
            }
        }
        try {
            $this->leases->renew($claim, $conn);
            if (! $this->enabled()) {
                $workerId = $claim->intent->subjectId ?? '';
                $this->worker->run($workerId, function (): void {
                    $this->lifecycle->enable(HandlerPolicy::MODULE, 'standard', false);
                });
            }
            if (! $this->enabled()) {
                throw new ExtensionException('handler', 403);
            }
        } finally {
            $conn->selectOne("select pg_advisory_unlock(hashtext('extensions.handler'))", [], false);
        }
    }

    public function enabled(): bool
    {
        $module = HandlerPolicy::MODULE;
        $status = $this->lifecycle->status($module);
        $context = $this->contexts->current();
        if ($status->name !== $module
            || $status->edition !== 'standard'
            || $status->pendingUpgrade
            || $status->codeVersion === ''
            || ! in_array($status->state, [ModuleState::Available, ModuleState::Enabled, ModuleState::Disabled], true)
            || ($status->state !== ModuleState::Available && $status->dbVersion !== $status->codeVersion)
            || ! $this->policy->check($context, $module, 'standard')->allowed
            || ! $this->gate->check($context, $module, 'standard')->allowed) {
            throw new ExtensionException('handler', 403);
        }

        return $status->state === ModuleState::Enabled;
    }
}
