<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Release;

use FlexCMS\Delivery\Release\Data\PointerState;
use FlexCMS\Delivery\Release\Data\ProcessReport;

final readonly class RefreshProcesses
{
    /**
     * Triggers an OS reload of FPM and long-lived workers via the injected adapter,
     * verifies OPcache/realpath caches cleared, and checks EVERY running process PID reports the target releaseId.
     *
     * @param  callable(PointerState): array{cachesCleared: bool, processes: list<array{pid: int, role: string, releaseId: string}>}  $reloader
     */
    public function run(PointerState $pointer, callable $reloader): ProcessReport
    {
        $result = $reloader($pointer);
        $cachesCleared = (bool) ($result['cachesCleared'] ?? false);
        /** @var list<array{pid: int, role: string, releaseId: string}> $processes */
        $processes = is_array($result['processes'] ?? null) ? $result['processes'] : [];

        $stalePids = [];
        $invalidPid = false;
        foreach ($processes as $proc) {
            if (! is_int($proc['pid'] ?? null) || $proc['pid'] <= 0) {
                $invalidPid = true;

                continue;
            }
            if (($proc['releaseId'] ?? '') !== $pointer->releaseId) {
                $stalePids[] = $proc['pid'];
            }
        }

        $reason = 'ok';
        if (! $cachesCleared) {
            $reason = 'caches_not_cleared';
        } elseif ($processes === []) {
            $reason = 'no_running_processes';
        } elseif ($invalidPid) {
            $reason = 'invalid_process_pid';
        } elseif ($stalePids !== []) {
            $reason = 'stale_process_version';
        }

        return new ProcessReport(
            refreshed: $reason === 'ok',
            releaseId: $pointer->releaseId,
            processes: $processes,
            stalePids: $stalePids,
            cachesCleared: $cachesCleared,
            reasonCode: $reason,
        );
    }
}
