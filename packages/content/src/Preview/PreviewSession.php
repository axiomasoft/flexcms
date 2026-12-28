<?php

declare(strict_types=1);

namespace FlexCMS\Content\Preview;

use Illuminate\Session\SessionManager;

/** Identity comes exclusively from the server session, never a header or Livewire property. */
final class PreviewSession
{
    public static function current(): string
    {
        /** @var SessionManager $session */
        $session = app('session');
        $id = $session->driver()->getId();

        return is_string($id) ? $id : '';
    }
}
