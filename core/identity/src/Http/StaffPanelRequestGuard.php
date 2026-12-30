<?php

declare(strict_types=1);

namespace FlexCMS\Identity\Http;

use FlexCMS\Identity\Models\StaffUser;
use FlexCMS\Panels\Contracts\PanelRequestGuard;
use Illuminate\Http\Request;

final readonly class StaffPanelRequestGuard implements PanelRequestGuard
{
    public function check(Request $request, string $panel): void
    {
        if ($panel !== 'admin') {
            return;
        }

        $user = auth()->guard(StaffUser::AUTH_GUARD)->user();
        if ($user instanceof StaffUser && (! $user->is_active || $user->revoked_at !== null)) {
            abort(403, 'forbidden');
        }
    }
}
