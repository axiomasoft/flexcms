<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Trust\Data;

final readonly class RequestedAction
{
    public const string ACTION_NEW_SALE = 'new_sale';

    public const string ACTION_EXISTING_ORDER = 'existing_order';

    public const string ACTION_INSTALL_RELEASE = 'install_release';

    public const string ACTION_OFFLINE_LOCAL_COPY = 'offline_local_copy';

    public function __construct(
        public string $action,
        public ?string $releaseId = null,
        public ?string $baseReleaseId = null,
        public ?string $orderOperationKey = null,
    ) {}
}
