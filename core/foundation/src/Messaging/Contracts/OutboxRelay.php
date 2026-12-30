<?php

declare(strict_types=1);

namespace FlexCMS\Foundation\Messaging\Contracts;

use FlexCMS\Foundation\Messaging\Data\LeasedMessage;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Throwable;

/**
 * Операторская сторона outbox: захват аренды, отметка результата.
 *
 * lease() — короткая транзакция без единого сетевого вызова внутри. Публикация
 * выполняется ПОСЛЕ её коммита; markPublished() и releaseWithBackoff() выполняются
 * отдельными запросами с fence-предикатом по владельцу аренды.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface OutboxRelay
{
    /** @return list<LeasedMessage> */
    public function lease(string $leaseOwner, int $batchSize): array;

    public function assertClaim(LeasedMessage $message): void;

    public function quarantine(LeasedMessage $message, Throwable $error): void;

    public function markPublished(LeasedMessage $message): void;

    public function releaseWithBackoff(LeasedMessage $message, Throwable $error): void;
}
