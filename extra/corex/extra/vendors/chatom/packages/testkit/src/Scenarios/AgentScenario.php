<?php

declare(strict_types=1);

namespace Chatom\Testkit\Scenarios;

use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Actors\Data\ActorRef;
use Chatom\Agents\Contracts\AgentTrigger;
use Chatom\Agents\Contracts\DurableAgentHandler;
use Chatom\Agents\Contracts\DurableAgentReply;
use Chatom\Agents\Data\AgentInvocation;
use Chatom\Agents\Triggers\ChannelTypeTrigger;
use Chatom\Agents\Triggers\CommandTrigger;
use Chatom\Agents\Triggers\DirectChannelTrigger;
use Chatom\Agents\Triggers\MentionTrigger;
use Chatom\Agents\Triggers\TextMentionTrigger;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Contracts\Messages;
use Chatom\Messages\Data\MessageView;
use Chatom\Messages\Data\SendMessage;
use Chatom\Messages\Models\Message;
use Chatom\Plugins\Contracts\GraphView;
use Chatom\Plugins\Exceptions\InvalidPluginGraphException;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Telemetry\Contracts\SignalRecorder;
use Chatom\Telemetry\Enums\SignalName;
use Chatom\Testkit\Internal\Support\StoredValue;
use Chatom\Testkit\PackageTestCase;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\PendingCommand;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use PHPUnit\Framework\Attributes\Test;

/** The consumer fixture supplies actual users and bots tables with overlapping ids. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
abstract class AgentScenario extends PackageTestCase
{
    /** @return array{ActorRef, ActorRef, ActorRef} human, first bot, second bot */
    abstract protected function createActors(): array;

    #[Test]
    public function typed_members_reply_once_and_retry_without_new_messages(): void
    {
        [$human, $first, $second] = $this->createActors();
        self::assertSame($human->id, $first->id);
        self::assertFalse($human->equals($first));
        $directory = $this->application()->make(ActorDirectory::class);
        self::assertNotSame($directory->resolve($human)::class, $directory->resolve($first)::class);
        $channel = Channel::query()->create(['type' => 'messaging', 'created_by_type' => $human->type, 'created_by_id' => $human->id]);
        foreach ([$human, $first, $second] as $actor) {
            ChannelMember::query()->create([
                'channel_id' => $channel->getKey(), 'actor_type' => $actor->type, 'actor_id' => $actor->id,
                'channel_role' => MemberRole::Member, 'joined_at' => now(), 'notifications' => true,
            ]);
        }
        $sent = $this->application()->make(Messages::class)->send($this->mention(ChannelId::from(StoredValue::string($channel->getKey())), $human, [$first, $second]));
        $body = $sent->message->body;
        self::assertSame('@'.$first.' @'.$second.' hello', $body);
        $deliveries = $this->pendingAgentDeliveries();
        self::assertCount(2, $deliveries);
        $this->relayAgents();
        self::assertSame(3, Message::query()->toBase()->count());
        $replies = Message::query()->where('sender_type', $first->type)->get();
        self::assertCount(2, $replies);
        foreach ($replies as $reply) {
            self::assertSame('echo: '.$body, $reply->getAttribute('body'));
        }
        foreach ($deliveries as $row) {
            DB::table('chatom_outbox_deliveries')->where('id', $row['id'])->update(['status' => 'pending', 'attempts' => 0]);
        }
        $this->relayAgents();
        self::assertSame(3, Message::query()->toBase()->count());
    }

    /**
     * A message that mentions $actors with structured `mention` nodes (an ActorRef each), then says $text.
     *
     * @param  list<ActorRef>  $actors
     */
    protected function mention(ChannelId $channel, ActorRef $sender, array $actors, string $text = 'hello'): SendMessage
    {
        $inline = [];

        foreach ($actors as $actor) {
            $inline[] = ['type' => 'mention', 'attrs' => ['actorType' => $actor->type, 'actorId' => $actor->id, 'label' => '@'.$actor]];
            $inline[] = ['type' => 'text', 'text' => ' '];
        }
        $inline[] = ['type' => 'text', 'text' => $text];

        return new SendMessage(
            channel: $channel,
            sender: $sender,
            content: MessageDocument::fromArray(['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => $inline]]]),
        );
    }

    /** @param list<ActorRef> $actors */
    protected function channel(array $actors, string $type = 'messaging'): ChannelId
    {
        $channel = Channel::query()->create(['type' => $type, 'created_by_type' => $actors[0]->type, 'created_by_id' => $actors[0]->id]);
        foreach ($actors as $actor) {
            ChannelMember::query()->create([
                'channel_id' => $channel->getKey(), 'actor_type' => $actor->type, 'actor_id' => $actor->id,
                'channel_role' => MemberRole::Member, 'joined_at' => now(), 'notifications' => true,
            ]);
        }

        return ChannelId::from(StoredValue::string($channel->getKey()));
    }

    #[Test]
    public function a_direct_channel_triggers_without_a_mention(): void
    {
        [$human, $bot] = $this->createActors();
        ChatomConfig::override(['chatom.channel_types.direct' => ['grants' => ['member' => ['send_message', 'edit_own_message']]]]);
        $this->application()->bind(MentionTrigger::class, DirectChannelTrigger::class);
        $this->application()->make(Messages::class)->send(SendMessage::text($this->channel([$human, $bot], 'direct'), $human, 'hello'));
        $this->relayAgents();
        self::assertSame(2, Message::query()->toBase()->count());
        self::assertSame('echo: hello', Message::query()->where('sender_type', 'bot')->firstOrFail()->getAttribute('body'));
    }

    #[Test]
    public function an_unmentioned_bot_stays_silent_and_a_mention_is_an_actor_ref_not_an_id_or_text(): void
    {
        [$human, $bot] = $this->createActors();
        $channel = $this->channel([$human, $bot]);
        $messages = $this->application()->make(Messages::class);
        // Text that looks like a mention of the bot is not one; nor is a mention of another actor, of the same id in
        // another actor type (a user with the bot's id), or of a longer id.
        foreach (['hello', '@'.$bot, '@'.$bot.' please'] as $body) {
            $messages->send(SendMessage::text($channel, $human, $body));
        }
        $messages->send($this->mention($channel, $human, [$human]));
        $messages->send($this->mention($channel, $human, [ActorRef::of($bot->type, $bot->id.'0')]));
        $messages->send($this->mention($channel, $human, [ActorRef::of($bot->type, $bot->id.'-other')]));
        $messages->send(new SendMessage(
            channel: $channel,
            sender: $human,
            content: MessageDocument::fromArray(['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [
                ['type' => 'mention', 'attrs' => ['actorType' => 'user', 'actorId' => $bot->id, 'label' => '@same-id-user']],
            ]]]]),
        ));
        self::assertSame([], $this->pendingAgentDeliveries());
        self::assertSame(7, Message::query()->toBase()->count());

        $messages->send($this->mention($channel, $human, [$bot]));
        self::assertCount(1, $this->pendingAgentDeliveries());
    }

    #[Test]
    public function a_text_mention_triggers_only_by_explicit_opt_in_and_only_as_a_whole_token(): void
    {
        [$human, $bot] = $this->createActors();
        $this->application()->bind(MentionTrigger::class, TextMentionTrigger::class);
        $channel = $this->channel([$human, $bot]);
        $messages = $this->application()->make(Messages::class);

        foreach (['hello', '@user:'.$human->id, '@'.$bot->type.':'.$bot->id.'0', '@'.$bot.'-other', 'mail@'.$bot, '`@'.$bot.'`', "```\n@".$bot."\n```", '> @'.$bot, '@'.$bot->id] as $body) {
            $messages->send(SendMessage::text($channel, $human, $body));
        }
        self::assertSame([], $this->pendingAgentDeliveries());

        $messages->send(SendMessage::text($channel, $human, 'hi @'.$bot.', please'));
        $messages->send(SendMessage::text($channel, $human, '@'.$bot));
        self::assertCount(2, $this->pendingAgentDeliveries());
    }

    #[Test]
    public function removing_membership_before_a_queued_reply_denies_the_send(): void
    {
        [$human, $bot] = $this->createActors();
        $channel = $this->channel([$human, $bot]);
        $this->application()->make(Messages::class)->send($this->mention($channel, $human, [$bot]));
        $delivery = $this->pendingAgentDeliveries()[0] ?? null;
        self::assertNotNull($delivery);
        ChannelMember::query()->where('actor_type', $bot->type)->where('actor_id', $bot->id)->delete();

        $this->relayAgents();
        $status = DB::table('chatom_outbox_deliveries')->where('id', $delivery['id'])->first();
        self::assertNotNull($status);
        self::assertSame('cancelled', $status->status);
        self::assertSame('AGENT_MEMBERSHIP_REVOKED', $status->last_error_code);
        self::assertSame(1, Message::query()->toBase()->count());
    }

    #[Test]
    public function a_rollback_does_not_enqueue_and_a_commit_does(): void
    {
        [$human, $bot] = $this->createActors();
        $channel = $this->channel([$human, $bot]);
        DB::beginTransaction();
        $this->application()->make(Messages::class)->send($this->mention($channel, $human, [$bot]));
        DB::rollBack();
        self::assertSame([], $this->pendingAgentDeliveries());
        self::assertSame(0, Message::query()->toBase()->count());
        DB::beginTransaction();
        $this->application()->make(Messages::class)->send($this->mention($channel, $human, [$bot]));
        DB::commit();
        self::assertCount(1, $this->pendingAgentDeliveries());
    }

    #[Test]
    public function a_progressive_reply_revises_its_draft_and_replays_the_send(): void
    {
        [$human, $bot] = $this->createActors();
        $channel = $this->channel([$human, $bot]);
        $this->application()->make(Messages::class)->send($this->mention($channel, $human, [$bot]));
        $delivery = $this->pendingAgentDeliveries()[0] ?? null;
        self::assertNotNull($delivery);
        $handlerClass = $this->agentHandlerClass($bot->type);
        $this->application()->bind($handlerClass, static fn (): DurableAgentHandler => new class implements DurableAgentHandler
        {
            public function handle(AgentInvocation $invocation, DurableAgentReply $reply): void
            {
                $reply->draft('answer', MessageDocument::fromPlainText('draft'));
                $reply->revise('answer', 'rev-1', MessageDocument::fromPlainText('finished'));
            }
        });
        $this->relayAgents();
        $draft = Message::query()->where('body', 'finished')->firstOrFail();
        self::assertSame(2, $draft->revision);
        self::assertSame(1, $draft->extra_data['chatom.agent.depth'] ?? null);
        DB::table('chatom_outbox_deliveries')->where('id', $delivery['id'])->update(['status' => 'pending', 'attempts' => 0]);
        $this->relayAgents();
        self::assertSame(2, Message::query()->toBase()->count());
        self::assertSame(2, $draft->refresh()->revision);
    }

    #[Test]
    public function the_depth_limit_stops_a_job_and_records_a_metric(): void
    {
        [$human, $bot] = $this->createActors();
        $channel = $this->channel([$human, $bot]);
        $recorder = new class implements SignalRecorder
        {
            public int $stopped = 0;

            public function count(SignalName $signal, int $value, array $labels = []): void
            {
                if ($signal === SignalName::AgentsLoopStopped) {
                    $this->stopped += $value;
                }
            }

            public function gauge(SignalName $signal, float $value, array $labels = []): void {}

            public function trace(string $name, array $fields = []): void {}
        };
        $this->application()->instance(SignalRecorder::class, $recorder);
        $base = $this->mention($channel, $bot, [$bot]);
        $this->application()->make(Messages::class)->send(new SendMessage(
            channel: $base->channel,
            sender: $base->sender,
            content: $base->content,
            space: $base->space,
            clientMessageId: $base->clientMessageId,
            silent: $base->silent,
            replyTo: $base->replyTo,
            parent: $base->parent,
            type: $base->type,
            extraData: ['chatom.agent.depth' => 3],
            contributions: $base->contributions,
        ));
        self::assertSame(1, $recorder->stopped);
        self::assertSame([], $this->pendingAgentDeliveries());
        self::assertSame(1, Message::query()->toBase()->count());
    }

    #[Test]
    public function trigger_policies_match_exact_channel_types_and_command_boundaries(): void
    {
        [$human, $bot] = $this->createActors();
        $channel = $this->channel([$human, $bot]);
        $message = $this->application()->make(Messages::class)->send($this->mention($channel, $human, [$bot]))->message;
        $trigger = $this->triggerFor(SpaceId::from('default'), $channel, $message, $bot);
        self::assertTrue(new ChannelTypeTrigger('messaging')->shouldTrigger($trigger));
        self::assertFalse(new ChannelTypeTrigger('direct')->shouldTrigger($trigger));
        foreach (['/echo' => true, '/echo hello' => true, '/echoes' => false, 'x /echo' => false] as $body => $expected) {
            $command = $this->application()->make(Messages::class)->send(SendMessage::text($channel, $human, $body))->message;
            self::assertSame($expected, new CommandTrigger('/echo')->shouldTrigger($this->triggerFor($trigger->space, $channel, $command, $bot)));
        }
    }

    #[Test]
    public function definitions_require_an_agent_provider_and_survive_the_cache_round_trip(): void
    {
        $pending = $this->artisan('chatom:optimize');
        self::assertInstanceOf(PendingCommand::class, $pending);
        self::assertSame(0, $pending->run());
        $graph = $this->application()->make(GraphView::class);
        self::assertArrayHasKey('bot', $graph->agents);
        $providers = ChatomConfig::actorProviders();

        try {
            ChatomConfig::override(['chatom.actors.providers' => []]);
            $this->application()->make(GraphView::class);
            self::fail('An agent definition requires an agent provider.');
        } catch (InvalidPluginGraphException $exception) {
            self::assertStringContainsString('AGENT_ACTOR_PROVIDER bot', $exception->getMessage());
        } finally {
            ChatomConfig::override(['chatom.actors.providers' => $providers]);
        }
    }

    #[Test]
    public function queue_serialization_preserves_the_original_trigger_on_retry(): void
    {
        [$human, $bot] = $this->createActors();
        $channel = $this->channel([$human, $bot]);
        $this->application()->make(Messages::class)->send($this->mention($channel, $human, [$bot]));
        $delivery = $this->pendingAgentDeliveries()[0] ?? null;
        self::assertNotNull($delivery);
        $payload = json_decode($delivery['payload'], true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);
        $invocationKey = StoredValue::string($payload['invocation_key'] ?? '');
        self::assertNotSame('', $invocationKey);
        $handlerClass = $this->agentHandlerClass($bot->type);
        $inner = $this->application()->make($handlerClass);
        self::assertInstanceOf(DurableAgentHandler::class, $inner);
        /** @var list<string> $seen */
        $seen = [];
        $record = static function (string $key) use (&$seen): void {
            $seen[] = $key;
        };
        $this->application()->instance($handlerClass, new readonly class($inner, $record) implements DurableAgentHandler
        {
            /** @param Closure(string): void $record */
            public function __construct(private DurableAgentHandler $inner, private Closure $record) {}

            public function handle(AgentInvocation $invocation, DurableAgentReply $reply): void
            {
                ($this->record)($invocation->invocationKey);
                $this->inner->handle($invocation, $reply);
            }
        });
        $this->relayAgents();
        DB::table('chatom_outbox_deliveries')->where('id', $delivery['id'])->update(['status' => 'pending', 'attempts' => 0]);
        $this->relayAgents();
        self::assertSame([$invocationKey, $invocationKey], $seen);
        self::assertSame(2, Message::query()->toBase()->count());
    }

    private function triggerFor(SpaceId $space, ChannelId $channel, MessageView $message, ActorRef $bot): AgentTrigger
    {
        return new AgentTrigger($space, $channel, $message, $bot);
    }

    private function relayAgents(): void
    {
        $pending = $this->artisan('chatom:relay', ['--central' => true, '--limit' => 20]);
        self::assertInstanceOf(PendingCommand::class, $pending);
        self::assertSame(0, $pending->run());
    }

    /**
     * @return list<array{id: int|string, payload: string}>
     */
    private function pendingAgentDeliveries(): array
    {
        $rows = DB::table('chatom_outbox_deliveries')
            ->where('consumer_key', 'core.agent')
            ->where('status', 'pending')
            ->orderBy('id')
            ->get(['id', 'payload'])
            ->all();

        $deliveries = [];
        foreach ($rows as $row) {
            $id = $row->id ?? null;
            self::assertTrue(is_int($id) || is_string($id));
            $deliveries[] = [
                'id' => $id,
                'payload' => StoredValue::string($row->payload ?? ''),
            ];
        }

        return $deliveries;
    }

    /** @return class-string */
    private function agentHandlerClass(string $actorType): string
    {
        return $this->application()->make(GraphView::class)->agents[$actorType]->handler;
    }
}
