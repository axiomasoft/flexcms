<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Release;

use DateTimeImmutable;
use DateTimeZone;
use FlexCMS\Delivery\Release\Data\ReleaseIntent;
use FlexCMS\Delivery\Release\Data\ReleaseProgress;
use FlexCMS\Delivery\Trust\CanonicalJson;

final readonly class ReleaseJournal
{
    public function __construct(
        private CurrentPointer $pointer = new CurrentPointer,
    ) {}

    /** @param array<string, mixed> $meta */
    public function record(ReleaseIntent $intent, string $phase, array $meta = []): void
    {
        if (! is_dir($intent->journalDir)) {
            mkdir($intent->journalDir, 0700, true);
        }
        $file = $this->filePath($intent->journalDir, $intent->operationId);
        $existing = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        $phases = is_array($existing) && is_array($existing['phases'] ?? null) ? $existing['phases'] : [];
        $phases[] = [
            'phase' => $phase,
            'at' => (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.u\Z'),
            'meta' => $meta,
        ];

        $doc = [
            'format' => 'release-journal.v1',
            'operationId' => $intent->operationId,
            'installationId' => $intent->installationId,
            'previousReleaseId' => $intent->previousReleaseId,
            'targetReleaseId' => $intent->targetReleaseId,
            'phases' => $phases,
        ];

        $pid = getmypid();
        $tmp = $file.'.tmp.'.($pid !== false ? $pid : 0).'.'.bin2hex(random_bytes(4));
        $fp = fopen($tmp, 'wb');
        if ($fp === false) {
            throw new ReleaseException('journal', 'journal_write_failed', 'Unable to open release journal temp file.');
        }
        fwrite($fp, CanonicalJson::encode($doc)."\n");
        fflush($fp);
        fsync($fp);
        fclose($fp);
        chmod($tmp, 0600);
        if (! rename($tmp, $file)) {
            @unlink($tmp);
            throw new ReleaseException('journal', 'journal_rename_failed', 'Unable to commit release journal.');
        }
    }

    public function read(string $operationId, string $journalDir, string $currentLink): ReleaseProgress
    {
        $file = $this->filePath($journalDir, $operationId);
        $actual = $this->pointer->inspect($currentLink);
        if (! is_file($file)) {
            return new ReleaseProgress(
                operationId: $operationId,
                installationId: '',
                previousReleaseId: '',
                targetReleaseId: '',
                phases: [],
                lastPhase: null,
                actualPointer: $actual,
                switched: false,
            );
        }

        $doc = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
        $rawPhases = is_array($doc) && is_array($doc['phases'] ?? null) ? $doc['phases'] : [];
        $phases = [];
        foreach ($rawPhases as $entry) {
            if (is_array($entry) && is_string($entry['phase'] ?? null) && is_string($entry['at'] ?? null)) {
                /** @var array<string, mixed> $meta */
                $meta = is_array($entry['meta'] ?? null) ? $entry['meta'] : [];
                $phases[] = [
                    'phase' => $entry['phase'],
                    'at' => $entry['at'],
                    'meta' => $meta,
                ];
            }
        }
        $lastPhase = $phases !== [] ? $phases[array_key_last($phases)]['phase'] : null;
        $targetReleaseId = is_array($doc) && is_string($doc['targetReleaseId'] ?? null) ? $doc['targetReleaseId'] : '';

        return new ReleaseProgress(
            operationId: $operationId,
            installationId: (string) ($doc['installationId'] ?? ''),
            previousReleaseId: (string) ($doc['previousReleaseId'] ?? ''),
            targetReleaseId: $targetReleaseId,
            phases: $phases,
            lastPhase: $lastPhase,
            actualPointer: $actual,
            switched: $actual->exists && $targetReleaseId !== '' && $actual->releaseId === $targetReleaseId,
        );
    }

    private function filePath(string $journalDir, string $operationId): string
    {
        $sanitized = preg_replace('/[^A-Za-z0-9._-]/', '_', $operationId);
        $safe = is_string($sanitized) && $sanitized !== '' ? $sanitized : 'op';

        return rtrim($journalDir, '/').'/'.$safe.'.json';
    }
}
