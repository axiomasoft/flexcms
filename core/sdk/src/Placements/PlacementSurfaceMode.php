<?php

declare(strict_types=1);

namespace FlexCMS\Sdk\Placements;

/**
 * Rendering surface of a placement:
 *  - `native_filament`: first-party Filament/Livewire component inside the admin shell;
 *  - `native_vue`: first-party SPA module component inside the shell;
 *  - `sandboxed_iframe`: third-party app in a strict sandboxed iframe;
 *  - `server_action_modal`: server-driven action modal;
 *  - `federated_sibling_shell`: first-party separate-database sibling app.
 */
enum PlacementSurfaceMode: string
{
    case NATIVE_FILAMENT = 'native_filament';
    case NATIVE_VUE = 'native_vue';
    case SANDBOXED_IFRAME = 'sandboxed_iframe';
    case SERVER_ACTION_MODAL = 'server_action_modal';
    case FEDERATED_SIBLING_SHELL = 'federated_sibling_shell';
}
