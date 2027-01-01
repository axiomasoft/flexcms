<?php

declare(strict_types=1);

namespace Flex\Setup;

use Closure;

/** Operator CLI token limited to one installation phase and its preselected subject. */
final readonly class VerifiedInstall
{
    /** @param Closure(): string $resolveAccount */
    private function __construct(
        public string $installationId,
        public string $subjectId,
        private Closure $resolveAccount,
    ) {}

    /**
     * @template T
     *
     * @param  Closure(self): T  $work
     * @return T
     */
    public static function run(InstallerAuthority $authority, string $installationId, Closure $work): mixed
    {
        $subject = Host::id('subject', $installationId);

        return $authority->run($subject, static fn (Closure $account): mixed => $work(
            new self($installationId, $subject, $account),
        ));
    }

    public function account(): string
    {
        return ($this->resolveAccount)();
    }
}
