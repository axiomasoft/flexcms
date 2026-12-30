<?php

declare(strict_types=1);

namespace FlexCMS\Runtime;

use FlexCMS\Outbox\DirtySet\RuntimePoisonedException;
use Illuminate\Contracts\Queue\Job;
use InvalidArgumentException;

final readonly class QueueContextBoundary
{
    public const string JOB = self::class.'@fire';

    public function __construct(private QueueRegistry $registry, private ConnectionHygiene $hygiene) {}

    /** @param array<string, mixed> $data */
    public function fire(Job $job, array $data): void
    {
        $envelope = $data['envelope'] ?? null;
        if (! is_string($envelope) || count($data) !== 1) {
            throw new InvalidArgumentException('Missing signed job data.');
        }
        $this->run($envelope);
        $job->delete();
    }

    public function run(string $envelope): mixed
    {
        try {
            return $this->hygiene->around(fn () => $this->registry->execute($envelope));
        } catch (RuntimePoisonedException $failure) {
            RuntimeServiceProvider::abortPoisoned($failure);
        }
    }
}
