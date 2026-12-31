<?php

declare(strict_types=1);

namespace Flex\Extensions\Contracts;

/**
 * Transitional marker interface for host-supplied readers exposing the active
 * publication generation without coupling `packages/extensions` to
 * `packages/publication`.
 */
interface PublicationHeadReader {}
