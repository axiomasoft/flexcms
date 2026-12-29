<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Http\Requests;

use Chatom\Configuration\Internal\Settings\MessageLimits;
use Chatom\Spaces\Contracts\SpaceSelector;
use Chatom\Spaces\Internal\SpaceRegistry;
use Closure;
use Packman\Attributes\Internal;

#[Internal]
trait ValidatesDocumentSize
{
    /**
     * Reject oversized sends and edits before the pipeline validates the canonical document.
     *
     * @return Closure(string, mixed, Closure(string): void): void
     */
    private function contentSizeRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $limits = $this->messageLimitsForRequest();
            if ($limits->unbounded || ! is_array($value)) {
                return;
            }

            $encoded = json_encode($value);
            if ($encoded === false) {
                $fail('The message content must be valid JSON.');

                return;
            }

            if ($limits->exceedsBytes(strlen($encoded))) {
                $fail("The message content may not exceed {$limits->maxContentBytes} bytes.");
            }
        };
    }

    /**
     * Reject multi-megabyte plain-text bodies at the HTTP validation edge before
     * wrapping into a MessageDocument.
     *
     * @return Closure(string, mixed, Closure(string): void): void
     */
    private function bodySizeRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $limits = $this->messageLimitsForRequest();

            if ($limits->unbounded || ! is_string($value)) {
                return;
            }

            if ($limits->exceedsBytes(strlen($value))) {
                $fail("The message body may not exceed {$limits->maxContentBytes} bytes.");
            }
        };
    }

    private function messageLimitsForRequest(): MessageLimits
    {
        $limits = $this->container->make(MessageLimits::class);

        if (! $this->container->bound(SpaceSelector::class) || ! $this->container->bound(SpaceRegistry::class)) {
            return $limits;
        }

        $spaceId = $this->container->make(SpaceSelector::class)->select($this);
        $resolvedId = ($spaceId === null || $spaceId === '') ? 'default' : $spaceId;
        $spaces = $this->container->make(SpaceRegistry::class);

        return $spaces->has($resolvedId)
            ? $limits->forSpace($spaces->get($resolvedId))
            : $limits;
    }
}
