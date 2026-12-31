<?php

declare(strict_types=1);

namespace Flex\Dam\Internal\Jobs;

use Flex\Dam\Conversions\Laravel\ConversionCoordinator;
use Flex\Dam\Internal\MediaOperationStore;
use Flex\Foundation\Context\Contracts\StoredWorkRunner;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Packman\Attributes\Internal;

#[Internal]
final class ConvertMedia implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    public function __construct(public readonly string $fileId, public readonly string $profileKey, public readonly string $operationKey) {}

    public function handle(MediaOperationStore $operations, StoredWorkRunner $runner, Application $app): void
    {
        $origin = $operations->conversionOrigin(fileId: $this->fileId, profileKey: $this->profileKey, operationKey: $this->operationKey);

        if ($origin === null) {
            return;
        }

        [$scope, $proof] = $origin;
        $runner->runStored(scope: $scope, proof: $proof, work: fn () => $app->make(ConversionCoordinator::class)->process(
            fileId: $this->fileId, profileKey: $this->profileKey, operationKey: $this->operationKey,
        ));
    }
}
