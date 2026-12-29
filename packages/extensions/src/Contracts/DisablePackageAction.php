<?php

declare(strict_types=1);

namespace FlexCMS\Extensions\Contracts;

/**
 * Transitional marker interface allowing the host composition root to decorate
 * extension disabling with publication fallback orchestration without coupling
 * `packages/extensions` to `packages/publication`.
 */
interface DisablePackageAction {}
