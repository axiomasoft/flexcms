<?php

declare(strict_types=1);

namespace Chatom\Channels\Data;

use Chatom\Channels\Contracts\GrantableAction;
use Chatom\Members\Enums\MemberRole;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Config\Contracts\ConfigReader;

/**
 * Behaviour-and-policy value object for a channel type. Holds ONLY
 * cheap, synchronous, app-global config: feature toggles, slow-mode, and the
 * role->action grant matrix (config-flag honesty). Infra-dependent features
 * (push, search, automod) are NOT modelled here — they live as driver bindings.
 *
 * Strictly orthogonal to a Space: a space references a type, it
 * does not absorb this configuration.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class ChannelTypeDefinition
{
    /**
     * @param  array<string, bool>  $features  capability id => on/off for this channel type; an absent id keeps the capability default
     * @param  array<string, array<int, string>>  $grants  MemberRole value => list of GrantableAction values
     */
    public function __construct(
        public bool $typingEvents = true,
        public bool $readEvents = true,
        public bool $reactions = true,
        public bool $threads = false,
        public array $features = [],
        public int $slowModeSeconds = 0,
        public array $grants = [],
    ) {}

    /**
     * Whether the given role is granted the given action for this channel type.
     */
    public function allows(MemberRole $role, GrantableAction|string $action): bool
    {
        $actionValue = $action instanceof GrantableAction ? $action->value : $action;

        return in_array(needle: $actionValue, haystack: $this->grants[$role->value] ?? [], strict: true);
    }

    /**
     * Compile a definition through the typed reader with aggregate diagnostics.
     */
    public static function fromReader(ConfigReader $config): self
    {
        return new self(
            typingEvents: $config->bool('typing_events', true),
            readEvents: $config->bool('read_events', true),
            reactions: $config->bool('reactions', true),
            threads: $config->bool('threads', false),
            features: self::features($config),
            slowModeSeconds: $config->int('slow_mode_seconds', 0, 0, 86_400),
            // Action values are checked once the plugin graph is known (ConfigurationCompiler::assertGrantableActions).
            grants: $config->stringListMap('grants', [], array_column(MemberRole::cases(), 'value')),
        );
    }

    /** @return array<string, bool> */
    private static function features(ConfigReader $config): array
    {
        $features = [];

        foreach ($config->subtree('features') as $id => $on) {
            if (! is_string($id) || $id === '' || ! is_bool($on)) {
                $config->fail('features', 'must map capability ids to booleans');

                continue;
            }
            $features[$id] = $on;
        }

        return $features;
    }

    /**
     * Immutable copy with the provided fields overridden.
     *
     * @param  array<string, bool>|null  $features
     * @param  array<string, array<int, string>>|null  $grants
     */
    public function with(
        ?bool $typingEvents = null,
        ?bool $readEvents = null,
        ?bool $reactions = null,
        ?bool $threads = null,
        ?array $features = null,
        ?int $slowModeSeconds = null,
        ?array $grants = null,
    ): self {
        return new self(
            typingEvents: $typingEvents ?? $this->typingEvents,
            readEvents: $readEvents ?? $this->readEvents,
            reactions: $reactions ?? $this->reactions,
            threads: $threads ?? $this->threads,
            features: $features ?? $this->features,
            slowModeSeconds: $slowModeSeconds ?? $this->slowModeSeconds,
            grants: $grants ?? $this->grants,
        );
    }
}
