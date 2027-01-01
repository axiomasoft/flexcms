<?php

declare(strict_types=1);

namespace App\Composition;

/** Only optional capabilities belong here. Required modules always boot with the edition. */
enum Capability: string
{
    case Chat = 'chat';
    case CustomFields = 'custom-fields';
    case ImportExport = 'import-export';
    case Intl = 'intl';
    case Notifications = 'notifications';
    case Runtime = 'runtime';
    case Scheduler = 'scheduler';
    case Search = 'search';
    case Tenancy = 'tenancy';
    case Tools = 'tools';
    case Webhooks = 'webhooks';
    case Workflow = 'workflow';

    public function availableFor(Edition $edition): bool
    {
        return match ($this) {
            self::Chat, self::Runtime => $edition->includesCms(),
            self::Notifications, self::Scheduler, self::Tools, self::Workflow => ! $edition->includesCms(),
            default => true,
        };
    }

    /** @return list<self> */
    public static function forEdition(Edition $edition): array
    {
        return array_values(array_filter(self::cases(), static fn (self $feature): bool => $feature->availableFor($edition)));
    }
}
