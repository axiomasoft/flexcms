<?php

declare(strict_types=1);

namespace Chatom\Attachments\Internal\Sections;

use Chatom\Attachments\Internal\Settings\AttachmentSettings;
use Chatom\Storage\Enums\MediaKind;
use Packman\Attributes\Internal;
use Packman\Config\Contracts\ConfigReader;
use Packman\Config\Contracts\ConfigSection;

#[Internal]
final class AttachmentsSection implements ConfigSection
{
    public function key(): string
    {
        return 'chatom-attachments';
    }

    public function settingsClass(): string
    {
        return AttachmentSettings::class;
    }

    public function compile(ConfigReader $config): AttachmentSettings
    {
        $types = array_column(MediaKind::cases(), 'value');
        $sizes = $config->intMap('max_size', ['default' => 26_214_400], 1, 10_737_418_240, allowedKeys: ['default', ...$types], doc: 'Maximum upload size in bytes per attachment type, plus the required default entry.');

        if (! isset($sizes['default'])) {
            $config->fail('max_size.default', 'is required');
        }

        return new AttachmentSettings(
            disk: $config->nullableString('disk', doc: 'Filesystem disk for attachment binaries; null uses the application default disk.'),
            allowedTypes: $config->stringList('allowed_types', [], $types, doc: 'Allow-list of MediaKind values; empty allows every type.'),
            maxSize: $sizes,
            unbounded: $config->unsafeBool('unsafe_unbounded', doc: 'Lift every attachment size limit. Unsafe: production requires chatom.unsafe.allow_in_production.'),
        );
    }
}
