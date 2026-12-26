<?php

declare(strict_types=1);

namespace FlexCMS\Render\Contracts;

/**
 * Declares a block data source reader owned by an optional module or package.
 */
interface BlockDataSource
{
    public function blockType(): string;

    /** @return class-string */
    public function readerClass(): string;
}
