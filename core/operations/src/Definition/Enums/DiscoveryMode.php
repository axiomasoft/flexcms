<?php

declare(strict_types=1);

namespace Flex\Operations\Definition\Enums;

/** Admission to the API index and public OpenAPI document. */
enum DiscoveryMode: string
{
    case Public = 'public';
    case Authenticated = 'authenticated';
}
