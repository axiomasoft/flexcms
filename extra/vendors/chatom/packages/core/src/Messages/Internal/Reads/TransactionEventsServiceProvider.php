<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Reads;

use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Foundation\Support\Providers\EventServiceProvider;
use Packman\Attributes\Internal;

/** Framework transaction lifecycle hooks only; domain work belongs to operation stages. */
#[Internal]
final class TransactionEventsServiceProvider extends EventServiceProvider
{
    protected $listen = [
        TransactionBeginning::class => [TransactionEpochs::class.'@began'],
        TransactionCommitted::class => [TransactionEpochs::class.'@ended'],
        TransactionRolledBack::class => [TransactionEpochs::class.'@ended'],
    ];

    /** Mandatory infrastructure hooks also apply when a host has an older event cache.
     * @return array<string, array<int, string>>
     */
    public function getEvents(): array
    {
        return $this->listens();
    }

    protected function configureEmailVerification(): void {}
}
