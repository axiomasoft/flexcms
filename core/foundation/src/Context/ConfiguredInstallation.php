<?php

declare(strict_types=1);

namespace Flex\Foundation\Context;

use InvalidArgumentException;

/**
 * Identity of the installation this deployment serves, read once from `config/flexcms.php`.
 * An empty installation id means the deployment is not installed yet: no request can be scoped.
 */
final readonly class ConfiguredInstallation
{
    public const string INITIAL_EPOCH = '0000000000000000000000000000000000000000000000000000000000000000';

    public function __construct(
        public string $installationId,
        public ?string $appId = null,
        public string $restoreEpoch = self::INITIAL_EPOCH,
    ) {
        if (preg_match('/\A[0-9a-f]{64}\z/D', $restoreEpoch) !== 1) {
            throw new InvalidArgumentException('flexcms.restore_epoch must be a 64-character lowercase hex string.');
        }
    }

    public static function fromConfig(mixed $config): self
    {
        $values = is_array($config) ? $config : [];
        $text = static fn (string $key): string => is_string($values[$key] ?? null) ? trim($values[$key]) : '';

        return new self(
            installationId: $text('installation_id'),
            appId: $text('app_id') !== '' ? $text('app_id') : null,
            restoreEpoch: $text('restore_epoch') !== '' ? $text('restore_epoch') : self::INITIAL_EPOCH,
        );
    }

    public function isInstalled(): bool
    {
        return $this->installationId !== '';
    }
}
