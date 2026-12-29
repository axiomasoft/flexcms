<?php

declare(strict_types=1);

namespace Chatom\Documents\Internal\Data;

use Chatom\Operations\Enums\ReceiptCode;
use Packman\Attributes\Internal;

#[Internal]
final readonly class ExtensionActionReceipt
{
    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $viewerState
     */
    public function __construct(
        public int $version,
        public array $data,
        public array $viewerState,
        public ReceiptCode $receipt,
        public ?string $eventId = null,
    ) {}
}
