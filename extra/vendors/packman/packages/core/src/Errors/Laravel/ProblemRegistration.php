<?php

declare(strict_types=1);

namespace Packman\Errors\Laravel;

use Closure;
use Illuminate\Contracts\Foundation\Application;
use Packman\Attributes\Internal;
use Packman\Errors\Contracts\ProblemRegistry;
use Packman\Errors\Enums\CoreErrorCode;
use Packman\Errors\Exceptions\ProblemRegistryException;

/** Holds the queue on the application so independent compositions never share registrations. */
#[Internal]
final class ProblemRegistration
{
    /** @var list<Closure(Application): void>|null */
    private ?array $callbacks = [];

    private bool $closed = false;

    public static function forApplication(Application $app): self
    {
        if (! $app->bound(self::class)) {
            $app->instance(self::class, new self);
        }

        $registration = $app->make(self::class);

        if ($registration->closed || $app->resolved(ProblemRegistry::class)) {
            throw self::frozen();
        }

        return $registration;
    }

    /** @param Closure(Application): void $callback */
    public function defer(Closure $callback): void
    {
        if ($this->callbacks === null) {
            throw self::frozen();
        }

        $this->callbacks[] = $callback;
    }

    public function finish(Application $app): void
    {
        $callbacks = $this->callbacks ?? throw self::frozen();

        // Callbacks may add definitions, but cannot recurse into compilation or
        // change the callback order. A failed hook must never publish a partial catalogue.
        $this->callbacks = null;

        try {
            foreach ($callbacks as $callback) {
                $callback($app);
            }
        } finally {
            $this->closed = true;
        }
    }

    private static function frozen(): ProblemRegistryException
    {
        return new ProblemRegistryException(errorCode: CoreErrorCode::RegistryFrozen, diagnostic: 'ERROR-REGISTRY-FROZEN');
    }
}
