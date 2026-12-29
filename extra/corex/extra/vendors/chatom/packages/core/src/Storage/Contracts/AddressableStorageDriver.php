<?php

declare(strict_types=1);

namespace Chatom\Storage\Contracts;

use Illuminate\Http\UploadedFile;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * A driver that can reserve a durable locator before writing bytes. Uploads
 * require this seam so a crashed process leaves a discoverable cleanup target.
 *
 * The key is the persisted storage identity: it is stored as is and handed back
 * to {@see delete()} and {@see temporaryUrl()}. {@see locator()} is the public
 * address of a key, derived on demand for the wire; it is not an identity.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface AddressableStorageDriver extends StorageDriver
{
    public function locator(string $key): string;

    public function storeAt(UploadedFile $file, string $key): void;
}
