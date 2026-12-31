<?php

declare(strict_types=1);

/*
 * Grants and their audit log are written in one transaction, and staff accounts live in the tenant scope,
 * so all of these tables are installed there together. Every other section keeps the package defaults.
 */
return [
    'schema' => ['scope' => 'tenant'],
];
