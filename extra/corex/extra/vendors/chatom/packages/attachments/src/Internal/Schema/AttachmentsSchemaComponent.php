<?php

declare(strict_types=1);

namespace Chatom\Attachments\Internal\Schema;

use Chatom\Attachments\Internal\Schema\Steps\V1;
use Chatom\Attachments\Internal\Schema\Steps\V2;
use Chatom\Schema\Contracts\SchemaComponent;
use Chatom\Schema\Data\SchemaSpace;
use Packman\Attributes\Internal;

/** Attachment rows of every space. */
#[Internal]
final class AttachmentsSchemaComponent implements SchemaComponent
{
    public function id(): string
    {
        return 'attachments';
    }

    public function tables(): array
    {
        return ['attachments'];
    }

    public function steps(): array
    {
        return [
            '2026_10_01_000101_create_attachments' => V1\CreateAttachments::class,
            '2026_11_14_000102_add_attachment_position' => V2\AddAttachmentPosition::class,
        ];
    }

    public function dependsOn(): array
    {
        return ['core'];
    }

    public function appliesTo(SchemaSpace $space): bool
    {
        return true;
    }
}
