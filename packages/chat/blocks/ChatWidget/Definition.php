<?php

declare(strict_types=1);

namespace FlexCMS\Chat\Blocks\ChatWidget;

final class Definition
{
    /** @return array<string, mixed> */
    public static function describe(): array
    {
        return [
            'key' => 'chat.widget',
            'schemaVersion' => 1,
            'viewContract' => 1,
            'slot' => 'main',
            'fields' => [
                'heading' => ['type' => 'text', 'max' => 120, 'required' => true],
                'subjectType' => ['type' => 'text', 'max' => 64, 'required' => false, 'nullable' => true],
                'subjectId' => ['type' => 'text', 'max' => 128, 'required' => false, 'nullable' => true],
                'channelType' => ['type' => 'choice', 'values' => ['support', 'messaging', 'team'], 'default' => 'support'],
            ],
            'variants' => [
                'default' => ['view' => 'views/default.blade.php', 'css' => []],
            ],
            'baseCss' => [],
            'publicData' => [
                'required' => ['heading', 'spaceKey'],
                'optional' => ['subjectType', 'subjectId', 'channelType', 'threadId'],
            ],
        ];
    }
}
