<?php

declare(strict_types=1);

namespace FlexCMS\Content\Preview;

use FlexCMS\Content\Exceptions\ContentException;

final readonly class PreviewSelection
{
    public function __construct(
        public string $ticketToken,
        public string $marker,
        public string $sessionId,
        public ?string $origin = null,
        public ?string $itemKey = null,
    ) {
        if ($ticketToken === '' || strlen($ticketToken) > 128) {
            throw new ContentException('invalid_ticket', 422, 'Preview ticket token is required.');
        }
        if ($marker === '' || strlen($marker) > 128) {
            throw new ContentException('invalid_marker', 422, 'Preview marker is required.');
        }
        if ($sessionId === '') {
            throw new ContentException('invalid_session', 401, 'Authenticated sessionId is required.');
        }
    }
}
