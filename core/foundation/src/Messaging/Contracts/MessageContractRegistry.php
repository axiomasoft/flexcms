<?php

declare(strict_types=1);

namespace FlexCMS\Foundation\Messaging\Contracts;

use FlexCMS\Foundation\Messaging\Data\MessageContract;
use FlexCMS\Foundation\Messaging\Exceptions\UnknownMessageContract;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Реестр объявленных контрактов сообщений (MSG-002).
 *
 * Запись в этом реестре — единственный способ сделать факт публикуемым. Ни подписка,
 * ни базовый класс события, ни рефлексия публикации не дают.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface MessageContractRegistry
{
    public function has(string $name, int $version): bool;

    /** @throws UnknownMessageContract */
    public function get(string $name, int $version): MessageContract;

    /** @return list<MessageContract> отсортирован по id() */
    public function all(): array;
}
