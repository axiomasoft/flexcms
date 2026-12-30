<?php

declare(strict_types=1);

namespace FlexCMS\Forms\Retention;

use DateTimeImmutable;
use DateTimeZone;
use FlexCMS\Forms\FormsRepository;
use FlexCMS\Foundation\Scheduling\Contracts\DueWakeupHandler;
use FlexCMS\Foundation\Scheduling\Data\WakeupDelivery;
use FlexCMS\Foundation\Scheduling\Data\WakeupHandlerDefinition;
use Psr\Clock\ClockInterface;

/**
 * Scheduled retention pruner integrated with `core/scheduler` (`DueWakeupHandler`).
 */
final readonly class RetentionPruner implements DueWakeupHandler
{
    public const string WAKEUP_KIND = 'forms.retention.prune';

    public const string WAKEUP_VERSION = '1';

    public function __construct(
        private FormsRepository $forms,
        private ?ClockInterface $clock = null,
    ) {}

    public static function handlerDefinition(): WakeupHandlerDefinition
    {
        return new WakeupHandlerDefinition(
            kind: self::WAKEUP_KIND,
            version: self::WAKEUP_VERSION,
            handler: self::class,
        );
    }

    public function handle(WakeupDelivery $delivery): void
    {
        $decoded = json_decode($delivery->request->payload->canonicalJson, true, flags: JSON_THROW_ON_ERROR);
        $payload = is_array($decoded) ? $decoded : [];
        $installationId = is_string($payload['installation_id'] ?? null) ? $payload['installation_id'] : null;
        $siteId = is_string($payload['site_id'] ?? null) ? $payload['site_id'] : null;
        $asOf = is_string($payload['as_of'] ?? null)
            ? new DateTimeImmutable($payload['as_of'])
            : ($this->clock?->now() ?? new DateTimeImmutable('now', new DateTimeZone('UTC')));

        $this->prune($asOf, $installationId, $siteId);
    }

    public function prune(
        ?DateTimeImmutable $now = null,
        ?string $installationId = null,
        ?string $siteId = null,
    ): int {
        return $this->forms->pruneExpired($now, $installationId, $siteId);
    }
}
