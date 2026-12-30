<?php

declare(strict_types=1);

namespace FlexCMS\Foundation\Foundation\Internal;

use Closure;
use FlexCMS\Foundation\Context\Contracts\CurrentWorkScope;
use FlexCMS\Foundation\Context\Data\AdmissionTicket;
use FlexCMS\Foundation\Context\Data\ProviderAttempt;
use FlexCMS\Foundation\Context\Laravel\DatabaseScopeControl;
use FlexCMS\Foundation\Data\Data\DataScope;
use FlexCMS\Foundation\Foundation\Contracts\ReferenceAdmission;
use FlexCMS\Foundation\Foundation\Data\ModuleRef;
use FlexCMS\Foundation\Foundation\Exceptions\LifecycleBlocked;
use Illuminate\Database\ConnectionInterface;
use Packman\Attributes\Internal;

#[Internal]
final readonly class DatabaseReferenceAdmission implements ReferenceAdmission
{
    /** @param Closure(DataScope,ConnectionInterface):?AdmissionTicket $ticketFor */
    public function __construct(private CurrentWorkScope $current, private Closure $ticketFor, private DatabaseScopeControl $control, private LifecycleCatalogue $catalogue) {}

    public function enlist(DataScope $scope, ConnectionInterface $connection, ModuleRef $target, ModuleRef ...$also): void
    {
        if ($connection->transactionLevel() < 1) {
            throw new LifecycleBlocked('Reference admission requires the owning transaction.');
        }
        $this->current->assert(scope: $scope, connection: $connection);
        $ticket = ($this->ticketFor)($scope, $connection) ?? throw new LifecycleBlocked('No verified transaction ticket.');
        $this->control->enlistTargets(ticket: $ticket, targets: $this->catalogue->packages($target, ...$also));
    }

    public function reserve(DataScope $scope, ProviderAttempt $attempt, ModuleRef $target, ModuleRef ...$also): AdmissionTicket
    {
        return $this->control->reserveTargets(scope: $scope, attempt: $attempt, targets: $this->catalogue->packages($target, ...$also));
    }
}
