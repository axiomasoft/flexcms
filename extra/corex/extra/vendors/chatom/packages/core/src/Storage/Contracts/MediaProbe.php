<?php

declare(strict_types=1);

namespace Chatom\Storage\Contracts;

use Chatom\Storage\Data\MediaProbeResult;
use Chatom\Storage\Enums\MediaKind;
use Illuminate\Http\UploadedFile;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Analyses an upload of one MediaKind. A plugin registers it with PluginRegistrar::mediaProbe(); at most one probe
 * exists per kind. An implementation must never invent a value it cannot measure: it throws an owner exception, which
 * rejects the upload.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface MediaProbe
{
    /** Called by the file provider for the registered kind only; throws an owner exception to reject the upload. */
    public function probe(UploadedFile $file, MediaKind $kind, MediaProbeResult $current): MediaProbeResult;
}
