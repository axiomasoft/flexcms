<?php

declare(strict_types=1);

namespace Flex\Chat\Config;

use Flex\Chat\Data\ChatOptions;
use Packman\Config\Contracts\ConfigReader;
use Packman\Config\Contracts\ConfigSection;

final class ChatConfigSection implements ConfigSection
{
    public function key(): string
    {
        return 'flexcms-chat';
    }

    public function settingsClass(): string
    {
        return ChatOptions::class;
    }

    public function compile(ConfigReader $config): ChatOptions
    {
        $modules = $config->subtree('modules');
        $flags = array_fill_keys(['attachments', 'forum', 'poll', 'voice_message', 'webhooks'], true);
        foreach ($modules as $key => $enabled) {
            if (! isset($flags[$key]) || ! is_bool($enabled)) {
                $config->fail('modules.'.$key, 'Expected a known Chatom module and a boolean flag.');

                continue;
            }
            $flags[$key] = $enabled;
        }

        return new ChatOptions(
            registerProviders: $config->bool('register_chatom_providers', true),
            attachments: $flags['attachments'],
            forum: $flags['forum'],
            poll: $flags['poll'],
            voiceMessage: $flags['voice_message'],
            webhooks: $flags['webhooks'],
        );
    }
}
