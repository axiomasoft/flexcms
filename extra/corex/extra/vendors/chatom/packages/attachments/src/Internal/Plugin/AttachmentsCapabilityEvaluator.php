<?php

declare(strict_types=1);

namespace Chatom\Attachments\Internal\Plugin;

use Chatom\Capabilities\Contracts\CapabilityEvaluator;
use Chatom\Capabilities\Enums\CapabilityState;
use Chatom\Spaces\Space;
use Packman\Attributes\Internal;

/** @internal */
#[Internal]
final class AttachmentsCapabilityEvaluator implements CapabilityEvaluator
{
    /** @param array<string,mixed> $config */
    public function state(Space $space, array $config): CapabilityState
    {
        if (! $space->featureEnabled('attachments')) {
            return CapabilityState::Disabled;
        }

        $models = is_array($config['models'] ?? null) ? $config['models'] : [];
        $class = $models['attachment'] ?? null;

        if (! is_string($class) || $class === '' || ! class_exists($class)) {
            return CapabilityState::Misconfigured;
        }

        // The configured model stores in the default space. A space with storage of its own offers files only through
        // a model bound to it (chatom:make-space), so its files never land in the tables of another space. Absent, not
        // misconfigured: the default-on capability must not fail the compile of a space that never asked for files.
        if (! $this->sharesDefaultStorage($space) && $space->model('attachment') === $class) {
            return CapabilityState::Absent;
        }

        return CapabilityState::Enabled;
    }

    private function sharesDefaultStorage(Space $space): bool
    {
        return $space->getId() === 'default' || $space->aliasOfId() === 'default';
    }
}
