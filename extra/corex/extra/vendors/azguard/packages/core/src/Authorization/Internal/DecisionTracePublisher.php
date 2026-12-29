<?php

declare(strict_types=1);

namespace AzGuard\Authorization\Internal;

use AzGuard\Events\Access\AccessDecided;
use AzGuard\Events\Internal\EventObservers;
use AzGuard\Kernel\Decision\AccessRequest;
use AzGuard\Kernel\Decision\Decision;
use AzGuard\Kernel\Identity\ActorRef;
use AzGuard\Panels\Panel;
use AzGuard\Sources\Database\DatabaseSource;
use DateTimeImmutable;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Str;
use Packman\Attributes\Internal;
use Throwable;

/**
 * @internal Publishes AccessDecided trace events to observers and Laravel's event dispatcher, deferring delivery
 * until after an active authority transaction commits.
 */
#[Internal]
final class DecisionTracePublisher
{
    /**
     * Publishes the decision when the panel traces decisions; otherwise nothing is built or dispatched. A decision
     * made inside a transaction the package holds open waits for its commit; a failing listener is reported and the
     * decision stands. The test kit watches the decisions of a panel that does not trace: it receives the event and the
     * dispatcher does not.
     */
    public function publish(Panel $panel, AccessRequest $request, Decision $decision, ?ActorRef $actor, DateTimeImmutable $now): void
    {
        $observers = $panel->sourceContainer()->make(EventObservers::class);
        $traced = $panel->settings()->traceDecisions();

        if (! $traced && ! $observers->active()) {
            return;
        }
        $event = new AccessDecided(
            eventId: strtolower((string) Str::ulid()),
            occurredAt: $now,
            panel: $panel->id(),
            tenant: $decision->scope->tenant,
            actor: $actor,
            correlationId: strtolower((string) Str::ulid()),
            state: $decision->state,
            subject: $request->subject(),
            permission: $request->permission(),
            context: $decision->scope->context,
            effect: $decision->effect,
            reason: $decision->reason,
            component: $decision->component,
        );
        $deliver = static function () use ($event, $observers, $traced, $panel): void {
            $observers->observe($event);

            if (! $traced) {
                return;
            }

            try {
                $panel->sourceContainer()->make(Dispatcher::class)->dispatch($event);
            } catch (Throwable $error) {
                report($error);
            }
        };
        $writer = $panel->writerSource();

        if (! $writer instanceof DatabaseSource || ! $writer->afterAuthorityCommit($deliver)) {
            $deliver();
        }
    }
}
