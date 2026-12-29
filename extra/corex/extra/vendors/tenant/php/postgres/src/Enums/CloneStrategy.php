<?php

declare(strict_types=1);

namespace Tenant\Postgres\Enums;

use Packman\Attributes\Api;

/** PostgreSQL CREATE DATABASE TEMPLATE cloning strategy. */
#[Api(since: '1.0')]
enum CloneStrategy: string
{
    case WalLog = 'WAL_LOG';
    case FileCopy = 'FILE_COPY';
}
