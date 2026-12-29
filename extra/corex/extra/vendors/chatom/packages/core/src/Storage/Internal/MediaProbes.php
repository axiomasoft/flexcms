<?php

declare(strict_types=1);

namespace Chatom\Storage\Internal;

use Chatom\Storage\Contracts\MediaProbe;
use Chatom\Storage\Data\MediaProbeResult;
use Chatom\Storage\Enums\MediaKind;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\UploadedFile;
use LogicException;
use Packman\Attributes\Internal;

/**
 * The probes plugins registered, one per MediaKind, resolved lazily when an upload of that kind arrives.
 * A kind without a probe yields the facts unchanged; a probe that throws rejects the upload.
 * Modules reach it through the public MediaProbe contract, which core binds to this dispatcher.
 *
 * @internal
 */
#[Internal]
final readonly class MediaProbes implements MediaProbe
{
    /** @param array<string, class-string<MediaProbe>> $map kind value => probe class */
    public function __construct(private Container $container, private array $map) {}

    public function has(MediaKind $kind): bool
    {
        return isset($this->map[$kind->value]);
    }

    public function probe(UploadedFile $file, MediaKind $kind, MediaProbeResult $current = new MediaProbeResult): MediaProbeResult
    {
        $class = $this->map[$kind->value] ?? null;

        if ($class === null) {
            return $current;
        }

        $probe = $this->container->make($class);

        if (! $probe instanceof MediaProbe) {
            throw new LogicException("Plugin contribution {$class} does not implement ".MediaProbe::class.'.');
        }

        return $probe->probe($file, $kind, $current);
    }
}
