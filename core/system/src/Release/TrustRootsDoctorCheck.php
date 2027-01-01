<?php

declare(strict_types=1);

namespace Flex\System\Release;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Flex\Foundation\Foundation\Contracts\DoctorCheck;
use Flex\Foundation\Foundation\Contracts\DoctorWarningCheck;
use Flex\Trust\Verify\CanonicalJson;
use Flex\Trust\Verify\Data\TrustRoots;
use Flex\Trust\Verify\TrustException;
use Throwable;

/**
 * Reports expired / not-yet-valid trust roots as `flex:doctor` errors and
 * warns `EXPIRY_WARNING_DAYS` (30 days) ahead of expiry so operators can rotate in time.
 */
final readonly class TrustRootsDoctorCheck implements DoctorCheck, DoctorWarningCheck
{
    /**
     * @param  (Closure(): DateTimeImmutable)|null  $now
     * @param  (Closure(): ?string)|null  $pathResolver
     */
    public function __construct(
        private ?string $trustRootsPath = null,
        private ?Closure $now = null,
        private int $warningDays = TrustRoots::EXPIRY_WARNING_DAYS,
        private ?Closure $pathResolver = null,
    ) {}

    public function check(): array
    {
        $resolved = $this->loadTrustRoots();
        if (is_string($resolved)) {
            return [$resolved];
        }
        if (! $resolved instanceof TrustRoots) {
            return [];
        }

        $at = $this->currentTime();
        $errors = [];

        if ($resolved->isNotYetValidAt($at)) {
            $errors[] = sprintf(
                'trust_root_not_yet_valid: trust root %s (v%d) is not valid until %s.',
                $resolved->rootKid,
                $resolved->version,
                $resolved->validFrom ?? 'unknown',
            );
        }

        if ($resolved->isExpiredAt($at)) {
            $errors[] = sprintf(
                'trust_root_expired: trust root %s (v%d) expired at %s.',
                $resolved->rootKid,
                $resolved->version,
                $resolved->validUntil ?? 'unknown',
            );
        }

        return $errors;
    }

    public function warnings(): array
    {
        $resolved = $this->loadTrustRoots();
        if (! $resolved instanceof TrustRoots) {
            return [];
        }

        $at = $this->currentTime();
        if (! $resolved->isExpiringWithin($at, $this->warningDays)) {
            return [];
        }

        $until = $resolved->validUntilAt();
        if (! $until instanceof DateTimeImmutable) {
            return [];
        }

        $secondsLeft = max(0, $until->getTimestamp() - $at->getTimestamp());
        $daysLeft = (int) ceil($secondsLeft / 86_400);

        return [sprintf(
            'trust_root_expiring_soon: trust root %s (v%d) expires in %d day(s) at %s.',
            $resolved->rootKid,
            $resolved->version,
            $daysLeft,
            $resolved->validUntil ?? $until->format('Y-m-d\TH:i:s\Z'),
        )];
    }

    private function loadTrustRoots(): TrustRoots|string|null
    {
        $path = $this->resolvePath();
        if ($path === null || $path === '' || ! is_file($path)) {
            return null;
        }

        $raw = @file_get_contents($path);
        if (! is_string($raw) || trim($raw) === '') {
            return "trust_roots_invalid: unable to read trust roots file '{$path}'.";
        }

        try {
            $decoded = CanonicalJson::decodeStrict($raw);
            if (! is_array($decoded)) {
                return "trust_roots_invalid: trust roots file '{$path}' must decode to a JSON object.";
            }

            /** @var array<string, mixed> $map */
            $map = [];
            foreach ($decoded as $k => $v) {
                $map[(string) $k] = $v;
            }

            return TrustRoots::fromArray($map);
        } catch (TrustException $e) {
            return 'trust_roots_invalid: '.$e->getMessage();
        } catch (Throwable) {
            return "trust_roots_invalid: unable to parse trust roots file '{$path}'.";
        }
    }

    private function resolvePath(): ?string
    {
        if ($this->trustRootsPath !== null && $this->trustRootsPath !== '') {
            return $this->trustRootsPath;
        }

        if ($this->pathResolver instanceof Closure) {
            $resolved = ($this->pathResolver)();

            return $resolved !== '' ? $resolved : null;
        }

        return null;
    }

    private function currentTime(): DateTimeImmutable
    {
        return $this->now instanceof Closure
            ? ($this->now)()
            : new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }
}
