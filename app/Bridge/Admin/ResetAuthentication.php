<?php

declare(strict_types=1);

namespace App\Bridge\Admin;

use Closure;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;

final class ResetAuthentication
{
    /** @param  Closure(Request): mixed  $next */
    public function handle(Request $request, Closure $next): mixed
    {
        $request->attributes->set('sites.http', true);
        $locale = app()->getLocale();
        $this->reset();
        try {
            return $next($request);
        } finally {
            app()->setLocale($locale);
            $this->reset();
            app()->forgetScopedInstances();
            $db = app(DatabaseManager::class);
            if ($db->connection()->transactionLevel() === 0) {
                $db->purge($db->getDefaultConnection());
            }
            $request->attributes->remove('sites.http');
        }
    }

    private function reset(): void
    {
        auth()->forgetGuards();
        app()->forgetInstance('auth.driver');
        Facade::clearResolvedInstance('auth.driver');
    }
}
