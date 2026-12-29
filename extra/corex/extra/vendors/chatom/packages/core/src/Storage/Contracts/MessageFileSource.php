<?php

declare(strict_types=1);

namespace Chatom\Storage\Contracts;

use Chatom\Spaces\Space;
use Chatom\Storage\Data\FileReference;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/** The one provider of the files of messages; registered with PluginRegistrar::messageFiles(). */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface MessageFileSource
{
    /**
     * Batch read for one space; core calls it once per page during MessageView hydration when Capability::Attachments is on.
     *
     * @param  list<string>  $messageIds
     * @return array<string, list<FileReference>> missing key = no files
     */
    public function files(Space $space, array $messageIds): array;
}
