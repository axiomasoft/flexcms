<?php

declare(strict_types=1);

namespace FlexCMS\Extensions\Blocks\Notice;

/** Preinstalled notice.v1 renderer. Package fields are mapped to plain text by the host. */
final class Definition
{
    /** @return array<string, mixed> */
    public static function describe(): array
    {
        return [
            'key' => 'extension.notice', 'schemaVersion' => 1, 'viewContract' => 1, 'slot' => 'main',
            'fields' => ['text' => ['type' => 'text', 'max' => 80, 'required' => true]],
            'variants' => ['default' => ['view' => 'views/default.blade.php', 'css' => []]],
            'baseCss' => [], 'requiredSlots' => ['text'], 'publicData' => ['required' => ['text']],
        ];
    }
}
