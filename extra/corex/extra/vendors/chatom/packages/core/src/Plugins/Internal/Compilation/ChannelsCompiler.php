<?php

declare(strict_types=1);

namespace Chatom\Plugins\Internal\Compilation;

use Chatom\Channels\Contracts\GrantableAction;
use Chatom\Channels\Data\ChannelTypeDefinition;
use Chatom\Channels\Enums\ChannelAction;
use Chatom\Plugins\PluginManifest;
use Chatom\Plugins\PluginRegistrar;
use Chatom\Spaces\ChatSpaceProvider;
use Packman\Attributes\Internal;
use ReflectionEnum;

/** @phpstan-import-type NormalizedDeclarations from PluginRegistrar */
#[Internal]
final readonly class ChannelsCompiler
{
    public function __construct(private ContributionChecks $checks) {}

    /**
     * @param  array<string, array{class: string, manifest: PluginManifest, declarations: NormalizedDeclarations}>  $enabled
     * @return array{channelTypes: array<string, ChannelTypeDefinition>, channelActions: array<string, string>, spaces: list<class-string<ChatSpaceProvider>>}
     */
    public function compile(array $enabled): array
    {
        foreach ($enabled as $id => $node) {
            $declarations = $node['declarations'];

            foreach ($declarations['spaces'] ?? [] as $class) {
                $this->checks->checkClass($id, $node, 'spaces', $class, ChatSpaceProvider::class);
            }

            foreach ($declarations['channelActions'] ?? [] as $class) {
                $this->checks->checkClass($id, $node, 'channelActions', $class, GrantableAction::class);
            }

            foreach ($declarations['channelTypes'] ?? [] as [$key]) {
                if (preg_match('/^[a-z][a-z0-9_]*$/', $key) !== 1) {
                    $this->checks->problems[] = "PLUGIN_INVALID_CONTRIBUTION {$id} channelType {$key}";
                }
            }
        }

        $channelTypes = [];
        $channelActions = [];
        /** @var list<class-string> $spaces */
        $spaces = [];

        foreach (ChannelAction::cases() as $core) {
            $this->checks->reserve('channel action', $core->value);
        }

        foreach ($enabled as $id => $node) {
            $declarations = $node['declarations'];

            foreach ($declarations['spaces'] ?? [] as $value) {
                if (in_array($value, $spaces, true)) {
                    continue;
                }

                if (class_exists($value)) {
                    $spaces[] = $value;
                }
            }

            foreach ($declarations['channelTypes'] ?? [] as [$type, $definition]) {
                if ($this->checks->claim('channel type', $type, $id)) {
                    $channelTypes[$type] = $definition;
                }
            }

            foreach ($declarations['channelActions'] ?? [] as $enum) {
                // checkClass() has already reported a class that is not a GrantableAction enum.
                if (! enum_exists($enum)) {
                    continue;
                }

                if ((string) new ReflectionEnum($enum)->getBackingType() !== 'string') {
                    $this->checks->problems[] = "PLUGIN_INVALID_CONTRIBUTION {$id} channelActions {$enum} must be string-backed";

                    continue;
                }

                foreach ($enum::cases() as $action) {
                    if ($this->checks->claim('channel action', $action->value, $id)) {
                        $channelActions[$action->value] = $id;
                    }
                }
            }
        }

        ksort($channelTypes, SORT_STRING);

        return [
            'channelTypes' => $channelTypes,
            'channelActions' => $channelActions,
            'spaces' => array_values(array_filter($spaces, static fn (string $class): bool => is_a($class, ChatSpaceProvider::class, true))),
        ];
    }
}
