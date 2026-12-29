<?php

declare(strict_types=1);

namespace Chatom\Operations\Internal\Bootstrap;

use Chatom\Authorization\Internal\SenderAuthorization;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Messages\Internal\Contracts\MessageRepository;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Internal\Services\RejectionReasons;
use Chatom\Messages\Internal\Views\MessageViewMapper;
use Chatom\Messages\Pipeline\CompletedMessage;
use Chatom\Messages\Pipeline\PersistedMessage;
use Chatom\Operations\Internal\Contracts\IdempotencyReceiptStore;
use Chatom\Operations\Internal\Contracts\OperationTransactions;
use Chatom\Operations\Internal\OperationHandles;
use Chatom\Operations\Internal\Pipeline\ContainerStageResolver;
use Chatom\Operations\Internal\Pipeline\Contracts\ReceiptGate;
use Chatom\Operations\Internal\Pipeline\OperationRunner;
use Chatom\Operations\Internal\Pipeline\SignalsOperationObserver;
use Chatom\Operations\Internal\Pipeline\StoreReceiptGate;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\TenantContext;
use Closure;
use Illuminate\Contracts\Foundation\Application;
use LogicException;
use Packman\Attributes\Internal;

/**
 * Receipt gate, operation runner and the shared decision frame. Closures bind only; nothing runs at register.
 */
#[Internal]
final class OperationBindings
{
    public static function register(Application $app): void
    {
        // One per request or job: its current() scope spans a Reauthorize phase or a replay, whoever reads a seat.
        $app->scoped(SenderAuthorization::class);
        $app->bind(ReceiptGate::class, static fn (Application $app): StoreReceiptGate => new StoreReceiptGate(
            store: $app->make(IdempotencyReceiptStore::class),
            spaces: $app->make(SpaceDefinitions::class),
            currentReads: self::currentReads($app),
        ));

        $app->bind(OperationRunner::class, static fn (Application $app): OperationRunner => new OperationRunner(
            pipelines: $app->make(RuntimeDefinitions::class)->pipelines,
            resolver: new ContainerStageResolver($app),
            transactions: $app->make(OperationTransactions::class),
            receipts: $app->make(ReceiptGate::class),
            observer: $app->make(SignalsOperationObserver::class),
            reasons: $app->make(RejectionReasons::class),
            currentReads: self::currentReads($app),
            handles: $app->make(OperationHandles::class),
            complete: static function (OperationContext $context) use ($app): void {
                if ($context->has(PersistedMessage::class)) {
                    $message = $app->make(MessageRepository::class)->findWithTrashed(
                        $context->get(PersistedMessage::class)->message->id->value, $context->space()->value,
                    );

                    if ($message === null) {
                        throw new LogicException('Persisted message is unavailable at completion.');
                    }
                    $mapper = $app->make(MessageViewMapper::class);
                    $command = $context->command();

                    if ($context->operation() === 'message.send' && $command instanceof SendMessageInput
                        && ($command->contributions['attachments'] ?? []) === []) {
                        $mapper->markFileless($message);
                    }
                    $context->put(new CompletedMessage($mapper->map($message, $app->make(SpaceDefinitions::class)->get($context->space()))));
                }
            },
            tenants: $app->make(TenantContext::class),
        ));
    }

    /**
     * Runs work in a decision frame of the request's SenderAuthorization: every seat read there is locked and current.
     *
     * @return Closure(Closure(): mixed): mixed
     */
    private static function currentReads(Application $app): Closure
    {
        return static fn (Closure $work): mixed => $app->make(SenderAuthorization::class)->deciding($work);
    }
}
