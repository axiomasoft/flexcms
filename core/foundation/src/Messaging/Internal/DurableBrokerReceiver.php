<?php

declare(strict_types=1);

namespace FlexCMS\Foundation\Messaging\Internal;

use Closure;
use FlexCMS\Foundation\Context\Contracts\StoredWorkRunner;
use FlexCMS\Foundation\Context\Exceptions\ScopeContextMismatch;
use FlexCMS\Foundation\Context\Exceptions\ScopeStale;
use FlexCMS\Foundation\Data\Contracts\DataScopeCodec;
use FlexCMS\Foundation\Messaging\Contracts\BrokerDeliverySource;
use FlexCMS\Foundation\Messaging\Contracts\BrokerReceiver;
use FlexCMS\Foundation\Messaging\Contracts\Inbox;
use FlexCMS\Foundation\Messaging\Contracts\MessageContractRegistry;
use FlexCMS\Foundation\Messaging\Data\ConsumerId;
use FlexCMS\Foundation\Messaging\Enums\BrokerReceipt;
use FlexCMS\Foundation\Messaging\Exceptions\InboxRefused;
use FlexCMS\Foundation\Messaging\Exceptions\InvalidMessage;
use FlexCMS\Foundation\Messaging\Exceptions\UnknownMessageContract;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\DatabaseManager;
use LogicException;
use Packman\Attributes\Internal;

#[Internal]
final readonly class DurableBrokerReceiver implements BrokerReceiver
{
    /** @param Closure():Container $application */
    public function __construct(private Closure $application) {}

    public function consume(ConsumerId $consumer, string $restrictedRef, Closure $apply): BrokerReceipt
    {
        $host = ($this->application)();
        $source = $host->make(BrokerDeliverySource::class);
        $wire = $source->read($consumer, $restrictedRef);

        if ($wire === null) {
            return BrokerReceipt::Quarantined;
        }

        try {
            [$message,$schema] = JsonCloudEventCodec::parse(json: $wire, scopes: $host->make(DataScopeCodec::class));
            $result = $host->make(StoredWorkRunner::class)->runStored($message->scope, $message->workProof(), function () use ($message, $schema, $consumer, $apply) {
                $app = ($this->application)();

                try {
                    JsonCloudEventCodec::validate(message: $message, schema: $schema, registry: $app->make(MessageContractRegistry::class));
                } catch (InvalidMessage|UnknownMessageContract $invalid) {
                    return $invalid;
                }
                $connection = $app->make(DatabaseManager::class)->connection();

                if ($connection->transactionLevel() !== 0) {
                    throw new LogicException('Broker delivery requires its own local commit before ACK.');
                }

                try {
                    return $connection->transaction(function () use ($app, $connection, $consumer, $message, $apply): BrokerReceipt {
                        if (! $app->make(Inbox::class)->claim($connection, $consumer, $message)) {
                            return BrokerReceipt::Duplicate;
                        }
                        $apply($connection, $message);

                        return BrokerReceipt::Applied;
                    });
                } catch (InboxRefused $refusal) {
                    return $refusal;
                }
            });

            if ($result instanceof InvalidMessage || $result instanceof UnknownMessageContract || $result instanceof InboxRefused) {
                throw $result;
            }

            return $result;
        } catch (InvalidMessage|UnknownMessageContract|ScopeContextMismatch|ScopeStale|InboxRefused $failure) {
            $source->quarantine($consumer, $restrictedRef, hash('sha256', $wire), $failure::class);

            return BrokerReceipt::Quarantined;
        }
    }
}
