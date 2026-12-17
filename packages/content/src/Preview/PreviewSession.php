<?php

declare(strict_types=1);

namespace FlexCMS\Content\Preview;

/** Identity comes exclusively from the server session, never a header or Livewire property. */
final class PreviewSession
{
    public static function current(): string
    {
        return app('session')->driver()->getId();
    }
}
