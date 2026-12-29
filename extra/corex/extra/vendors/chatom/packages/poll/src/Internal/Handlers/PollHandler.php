<?php

declare(strict_types=1);

namespace Chatom\Poll\Internal\Handlers;

use Chatom\Actors\Data\ActorRef;
use Chatom\Authorization\Contracts\Authorizer;
use Chatom\Authorization\Exceptions\ActionNotAllowedException;
use Chatom\Channels\Enums\ChannelAction;
use Chatom\Documents\Contracts\ExtensionHandler;
use Chatom\Documents\Contracts\ProvidesViewerProjection;
use Chatom\Documents\Data\ExtensionActionResult;
use Chatom\Documents\Data\NodeActionContext;
use Chatom\Documents\Data\NodeActionProjection;
use Chatom\Documents\Data\NodeActionReadContext;
use Chatom\Messages\Contracts\MessageReadLocks;
use Chatom\Messages\Data\MessageSnapshot;
use Chatom\Poll\Data\PollData;
use Chatom\Poll\Internal\Persistence\PollBallotRepository;
use Chatom\Poll\Internal\Services\PollAggregateCalculator;
use Chatom\Poll\Models\Internal\PollExtension;
use Chatom\Spaces\Data\SpaceId;
use Illuminate\Validation\ValidationException;
use Packman\Attributes\Internal;

/**
 * The server-authoritative vote round-trip for the `chatom.poll` extension — the
 * interactive worked example of the framework, modeled on ReactionService's
 * transition-or-noop discipline and core's CounterHandler fixture.
 *
 * It runs INSIDE ExtensionActionService's transaction (the service owns
 * DB::transaction; the handler never opens its own) and AFTER the service-level
 * gate (membership + InteractWithExtension) has already authorized the actor. It
 * still rejects an unknown optionId as defense-in-depth, exactly as the contract
 * asks: the payload describes content, the handler describes the state transition.
 *
 * The action contract:
 *   action_id = 'vote'
 *   value     = <optionId>            (single-select)
 *           or  [<optionId>, ...]     (multiselect)
 *
 * The vote write:
 *   - single-select: DELETE the actor's prior ballots for this instance, INSERT the
 *     chosen one (re-voting the SAME option is a no-op — same single row survives).
 *   - multiselect: TOGGLE each chosen option — insert it if absent, delete it if the
 *     actor already cast it.
 *
 * After the write the AGGREGATE { tallies, totalVotes } is recomputed from the
 * chatom_poll_votes rows (like reaction_summary) and written to the instance child
 * row `data` ONLY IF it changed (a no-op re-vote leaves `data` untouched), so the
 * service's wasChanged() gate fires `extension.updated` only on a real transition.
 * The return is the actor's PROJECTED state { tallies, totalVotes, voted } — the
 * actor's own ballots, the REST-response truth an optimistic UI reconciles against.
 */
#[Internal]
final readonly class PollHandler implements ExtensionHandler, ProvidesViewerProjection
{
    public const string ACTION_VOTE = 'vote';

    public const string ACTION_CLOSE = 'close';

    public function __construct(
        private MessageReadLocks $locks,
        private Authorizer $authorizer,
        private PollBallotRepository $ballots,
        private PollAggregateCalculator $calculator,
    ) {}

    /**
     * The result carries the actor projection and shared state after the action.
     */
    public function handle(NodeActionContext $context): ExtensionActionResult
    {
        $this->locks->assertValid($context->locks, $context->key->space, [$context->message->channel]);

        if (! in_array($context->actionId, [self::ACTION_VOTE, self::ACTION_CLOSE], true)) {
            throw ValidationException::withMessages([
                'action_id' => ["Unknown poll action [{$context->actionId}]."],
            ]);
        }

        if ($context->actionId === self::ACTION_CLOSE
            && ! $context->message->sender->equals($context->actor)
            && ! $this->authorizer->can($context->actor, ChannelAction::DeleteAnyMessage, $context->message->channel, $context->key->space)
        ) {
            throw ActionNotAllowedException::forMessage('Only the poll author or a channel moderator may close this poll.');
        }

        $instance = $this->ballots->findInstance($context->key->space, $context->key->message, $context->key->instanceId, forUpdate: true);
        $before = $instance->data;
        $config = $this->config($context->message, $context->key->instanceId);

        if ($context->actionId === self::ACTION_CLOSE) {
            $this->close(instance: $instance);
        } else {
            $this->vote(space: $context->key->space, instance: $instance, actor: $context->actor, value: $context->value, config: $config);
        }

        $projection = $this->projection($instance, $context->actor, $config);

        return new ExtensionActionResult(
            $this->calculator->canonical($before ?? []) !== $this->calculator->canonical($instance->data ?? []),
            $projection['response'],
            $this->calculator->instanceData($instance),
            $projection['viewer'],
        );
    }

    public function projectAction(NodeActionReadContext $context): NodeActionProjection
    {
        $this->locks->assertValid($context->locks, $context->key->space, [$context->message->channel]);
        $instance = $this->ballots->findInstance($context->key->space, $context->key->message, $context->key->instanceId, forUpdate: false);
        $projection = $this->projection($instance, $context->actor, $this->config($context->message, $context->key->instanceId));

        return new NodeActionProjection($projection['response'], $context->state->data, $projection['viewer']);
    }

    /**
     * The READ-path generalization of the vote-response projection: the
     * viewer's own ballots for EVERY poll instance on the page, in ONE batched query
     * keyed by (message_id, instance_id) — no per-instance N+1.
     *
     * @param  array<int, array{messageId: string, instanceId: string, space: string, actorType: string}>  $instances
     * @return array<string, array<string, array<string, mixed>>> messageId => instanceId => { voted, option_ids }
     */
    public function projectForViewer(string $viewerId, array $instances): array
    {
        return $this->ballots->projectForViewer($viewerId, $instances);
    }

    private function close(PollExtension $instance): void
    {
        $data = $this->calculator->instanceData($instance);

        if (($data['closed'] ?? false) === true) {
            return;
        }

        $data['closed'] = true;
        $this->ballots->saveInstanceData($instance, $data);
    }

    private function vote(SpaceId $space, PollExtension $instance, ActorRef $actor, mixed $value, PollData $config): void
    {
        if (($this->calculator->instanceData($instance)['closed'] ?? false) === true) {
            throw ValidationException::withMessages([
                'value' => ['This poll is closed.'],
            ]);
        }

        $chosen = $this->normalizeChosen(value: $value, config: $config);

        $deltas = $this->ballots->writeVotes(
            space: $space,
            instance: $instance,
            actor: $actor,
            chosen: $chosen,
            allowMultiselect: $config->allowMultiselect,
        );

        $this->refreshAggregate(instance: $instance, config: $config, deltas: $deltas);
    }

    /**
     * Maintain the aggregate { tallies, totalVotes } incrementally in O(options)
     * when prior tallies are initialized, falling back to full ballot aggregation
     * only on first write or if a delta underflows.
     *
     * @param  array<string, int>  $deltas
     */
    private function refreshAggregate(PollExtension $instance, PollData $config, array $deltas): void
    {
        $current = $this->calculator->instanceData($instance);
        $aggregate = $this->calculator->applyDeltas($current, $config, $deltas);

        $aggregate ??= $this->calculator->assembleAggregate(
            counts: $this->ballots->countBallotsByOption($instance),
            optionIds: array_values($config->optionIds()),
        );

        if (($current['closed'] ?? false) === true) {
            $aggregate['closed'] = true;
        }

        if ($this->calculator->canonical($current) === $this->calculator->canonical($aggregate)) {
            return;
        }

        $this->ballots->saveInstanceData($instance, $aggregate);
    }

    /**
     * The actor's projected view: the shared aggregate plus THIS actor's own
     * ballots. `voted` is a single optionId (single-select), a list of optionIds
     * (multiselect) or null when the actor has not voted — the per-viewer projection
     * that never lives in a stored column or the broadcast.
     *
     * @return array{response: array<string, mixed>, viewer: array<string, mixed>|null}
     */
    private function projection(PollExtension $instance, ActorRef $actor, PollData $config): array
    {
        $shared = $this->calculator->instanceData($instance);
        $aggregate = [
            'tallies' => $shared['tallies'] ?? array_fill_keys($config->optionIds(), 0),
            'totalVotes' => $shared['totalVotes'] ?? 0,
        ];

        $own = $this->ballots->actorBallots($instance, $actor);

        return [
            'response' => [
                'instanceId' => $this->nodeInstanceId($instance),
                'tallies' => $aggregate['tallies'],
                'totalVotes' => $aggregate['totalVotes'],
                'closed' => ($shared['closed'] ?? false) === true,
                'voted' => $this->projectVoted(own: $own, allowMultiselect: $config->allowMultiselect),
            ],
            'viewer' => $own === [] ? null : ['voted' => true, 'option_ids' => $own],
        ];
    }

    /**
     * Shape the actor's own ballots for the projection: null when none, a single
     * optionId for single-select, the list for multiselect.
     *
     * @param  list<string>  $own
     * @return string|list<string>|null
     */
    private function projectVoted(array $own, bool $allowMultiselect): string|array|null
    {
        if ($own === []) {
            return null;
        }

        if ($allowMultiselect) {
            return $own;
        }

        return $own[0];
    }

    /**
     * Validate the action `value` into the non-empty list of chosen option ids,
     * rejecting an unknown option or an empty/typeshape-wrong vote with a
     * ValidationException (422) — defense-in-depth behind the service gate.
     *
     * @return array<int, string>
     */
    private function normalizeChosen(mixed $value, PollData $config): array
    {
        $chosen = match (true) {
            $value === null, $value === false => [],
            is_array($value) => array_values(array_map($this->optionId(...), $value)),
            default => [$this->optionId($value)],
        };

        $chosen = array_values(array_unique(array_filter(
            $chosen,
            static fn (string $id): bool => $id !== '',
        )));

        if ($chosen === []) {
            throw ValidationException::withMessages([
                'value' => ['A vote must name at least one poll option.'],
            ]);
        }

        if (! $config->allowMultiselect && count($chosen) > 1) {
            throw ValidationException::withMessages([
                'value' => ['This poll accepts a single option per vote.'],
            ]);
        }

        foreach ($chosen as $optionId) {
            if (! $config->hasOption($optionId)) {
                throw ValidationException::withMessages([
                    'value' => ["Unknown poll option [{$optionId}]."],
                ]);
            }
        }

        return $chosen;
    }

    /**
     * The frozen poll CONFIG (question/options/allowMultiselect) for this instance,
     * read from the message document node whose instanceId matches — the durable
     * source of the option allowlist and the multiselect flag. Kept out of the
     * instance `data` so that column stays strictly the aggregate.
     */
    private function config(MessageSnapshot $message, string $instanceId): PollData
    {
        return $this->calculator->configFromSnapshot($message, $instanceId) ?? PollData::fromArray([]);
    }

    private function nodeInstanceId(PollExtension $instance): string
    {
        /** @var string|null $id The polls instance_id column. */
        $id = $instance->getAttribute('instance_id');

        return (string) $id;
    }

    private function optionId(mixed $value): string
    {
        if (is_string($value) || is_int($value)) {
            return (string) $value;
        }

        throw ValidationException::withMessages(['value' => ['A vote must name scalar poll option ids.']]);
    }
}
