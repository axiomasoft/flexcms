<?php

declare(strict_types=1);

namespace FlexCMS\Trust;

use Illuminate\Support\Facades\DB;

final readonly class TrustReceiptStore
{
    /** @param array<string, mixed> $row */
    public function insert(array $row): void
    {
        DB::table('trs_receipts')->insert($row);
    }

    public function exists(): bool
    {
        return DB::table('trs_receipts')->exists();
    }

    public function count(): int
    {
        return DB::table('trs_receipts')->count();
    }

    /** @param array<string, mixed> $criteria */
    public function existsWhere(array $criteria): bool
    {
        return DB::table('trs_receipts')->where($criteria)->exists();
    }
}
