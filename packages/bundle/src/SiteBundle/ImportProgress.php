<?php

declare(strict_types=1);

namespace Flex\Bundle\SiteBundle;

use Closure;
use Flex\Bundle\Data\BundleJob;
use Flex\Bundle\Exceptions\BundleException;
use Flex\Bundle\Persistence\BundleJobRepository;
use Flex\Foundation\Context\ExecutionContext;
use Generator;

/** @internal One attempt only. On failure reload the last committed checkpoint from bnd_jobs. */
final class ImportProgress
{
    public readonly IdRemapper $ids;

    /** @var array<string, array<string, int>> */
    public array $latestRevisions = [];

    /** @var array<string, array{count: int, releaseNo?: ?int}> */
    private array $completed = [];

    private string $committedFingerprint = '';

    /**
     * @param  ?Closure(string): void  $afterSection
     * @param  Closure(): void  $authorize
     */
    public function __construct(
        private readonly BundleJobRepository $jobs,
        private readonly BundleJob $job,
        private readonly string $digest,
        private readonly ?Closure $afterSection,
        private readonly Closure $authorize,
        private readonly ExecutionContext $ctx,
        private readonly string $actorId,
    ) {
        $raw = is_array($job->report['privateCheckpoint'] ?? null) ? $job->report['privateCheckpoint'] : [];

        if ($job->report !== null && ! $this->validCheckpoint($raw)) {
            throw new BundleException('checkpoint_unavailable', 409, 'Import checkpoint is missing, incompatible or incomplete.');
        }

        /** @var array<string, array<string, string>> $idMap */
        $idMap = [];
        $rawIdMap = is_array($raw['idMap'] ?? null) ? $raw['idMap'] : [];
        foreach ($rawIdMap as $namespace => $entries) {
            if (! is_array($entries)) {
                continue;
            }
            $ns = (string) $namespace;
            foreach ($entries as $oldId => $newId) {
                if (is_string($newId)) {
                    $idMap[$ns][(string) $oldId] = $newId;
                }
            }
        }

        $this->ids = IdRemapper::fromArray($idMap);

        $rawCompleted = is_array($raw['completedSections'] ?? null) ? $raw['completedSections'] : [];
        foreach ($rawCompleted as $section => $meta) {
            if (! is_array($meta)) {
                continue;
            }
            $entry = [
                'count' => is_int($meta['count'] ?? null) ? $meta['count'] : 0,
            ];
            if (array_key_exists('releaseNo', $meta)) {
                $entry['releaseNo'] = is_int($meta['releaseNo']) ? $meta['releaseNo'] : null;
            }
            $this->completed[(string) $section] = $entry;
        }

        // Older completed jobs contain counts but no ID map. Never replay writes or invent a report.
        if ($job->status === 'completed' && (
            array_diff([...BundleManifestV2::SECTIONS, 'placements'], array_keys($this->completed)) !== []
            || ! array_key_exists('releaseNo', $this->completed['releases'] ?? [])
            || ! is_array($raw['idMap'] ?? null)
            || ! is_array($raw['latestRevisions'] ?? null)
        )) {
            throw new BundleException('checkpoint_unavailable', 409, 'Completed import has no complete checkpoint.');
        }

        $rawLatest = is_array($raw['latestRevisions'] ?? null) ? $raw['latestRevisions'] : [];
        foreach ($rawLatest as $docId => $locales) {
            if (! is_array($locales)) {
                continue;
            }
            foreach ($locales as $locale => $revNo) {
                if (is_int($revNo)) {
                    $this->latestRevisions[(string) $docId][(string) $locale] = $revNo;
                }
            }
        }
    }

    /**
     * Keep forward references stable across restarts, including a failure in the first section.
     *
     * @param  list<mixed>  $documents
     * @param  list<mixed>  $forms
     */
    public function reserveIds(array $documents, array $forms): void
    {
        foreach ($documents as $doc) {
            if (is_array($doc) && is_string($doc['documentId'] ?? null)) {
                $this->ids->map('document', $doc['documentId']);
            }
        }
        foreach ($forms as $form) {
            if (is_array($form) && is_string($form['id'] ?? null)) {
                $this->ids->map('form', $form['id']);
            }
        }
        // A pre-upgrade reader refuses to resume a job with cursors and no legacy checkpoint.
        $this->jobs->recordCursor($this->job->jobId, 'policy', 'private-media-v1');
        $this->committedFingerprint = $this->persist();
    }

    private function persist(): string
    {
        $checkpoint = $this->checkpoint();
        $this->jobs->saveCheckpoint($this->job->jobId, $checkpoint);

        return $checkpoint['privateMedia'];
    }

    /**
     * Run the lazy writer only after locking and authorizing the current checkpoint.
     * Each imported item yields its cursor key. Only the last key survives a section commit.
     *
     * @param  Generator<int, string>  $items
     */
    public function commitSection(string $section, Generator $items): void
    {
        if (isset($this->completed[$section])) {
            return;
        }

        $this->committedFingerprint = $this->jobs->db()->transaction(function () use ($section, $items): string {
            $this->assertCurrent();
            $count = 0;
            $lastKey = null;
            foreach ($items as $key) {
                $count++;
                $lastKey = $key;
            }
            if ($lastKey !== null) {
                // V2 stores placement progress in the media cursor.
                $this->jobs->recordCursor($this->job->jobId, $section === 'placements' ? 'media' : $section, $lastKey);
            }
            $this->completed[$section] = ['count' => $count];
            ($this->authorize)();

            return $this->persist();
        });

        if ($this->afterSection instanceof Closure) {
            ($this->afterSection)($section);
        }
    }

    public function markFailed(string $errorCode): void
    {
        // The failed section may have changed the in-memory maps before it rolled back.
        $this->jobs->db()->transaction(function () use ($errorCode): void {
            $job = $this->jobs->lockJob($this->job->jobId);
            if ($job?->status === 'running'
                && ($job->report['privateCheckpoint']['privateMedia'] ?? null) === $this->committedFingerprint) {
                $this->jobs->markFailed($job->jobId, $errorCode);
            }
        });
    }

    public function assertCurrent(): void
    {
        $job = $this->jobs->lockJob($this->job->jobId);
        if ($job?->status !== 'running' || ! $this->validCheckpoint(is_array($job->report['privateCheckpoint'] ?? null) ? $job->report['privateCheckpoint'] : [])
            || ($job->report['privateCheckpoint']['privateMedia'] ?? null) !== $this->committedFingerprint) {
            throw new BundleException('stale_checkpoint', 409, 'Another attempt changed this job.');
        }
        ($this->authorize)();
    }

    /** @param array<array-key, mixed> $raw */
    private function validCheckpoint(array $raw): bool
    {
        $expected = $raw['privateMedia'] ?? null;
        unset($raw['privateMedia']);

        return is_string($expected) && hash_equals($this->fingerprint($raw), $expected);
    }

    /** @param array<array-key, mixed> $data */
    private function fingerprint(array $data): string
    {
        return hash('sha256', BundleManifestV2::canonicalJson([
            'private-media-v1', $this->job->jobId, $this->digest, $this->ctx->toScalarProjection(), $this->actorId, $data,
        ]));
    }

    public function hasReleaseCheckpoint(): bool
    {
        return isset($this->completed['releases']);
    }

    public function markCompleted(?int $releaseNo = null): SiteBundleImportReport
    {
        $this->completed['releases'] ??= [
            'count' => $releaseNo === null ? 0 : 1,
            'releaseNo' => $releaseNo,
        ];
        $report = $this->report();
        $this->jobs->markCompleted($this->job->jobId, [
            'blueprints' => $report->blueprintsImported,
            'mediaFiles' => $report->mediaFilesImported,
            'documents' => $report->documentsImported,
            'revisions' => $report->revisionsImported,
            'placements' => $report->placementsImported,
            'forms' => $report->formsImported,
            'redirects' => $report->redirectsImported,
            'settings' => $report->settingsImported,
            'releaseNo' => $report->releaseNo,
            'referenceMultisetVerified' => $report->referenceMultisetVerified,
            'privateCheckpoint' => $this->checkpoint(),
        ], $this->digest);

        return $report;
    }

    public function report(): SiteBundleImportReport
    {
        return new SiteBundleImportReport(
            jobId: $this->job->jobId,
            bundleDigest: $this->digest,
            blueprintsImported: $this->completed['blueprints']['count'] ?? 0,
            mediaFilesImported: $this->completed['media']['count'] ?? 0,
            documentsImported: $this->completed['documents']['count'] ?? 0,
            revisionsImported: $this->completed['revisions']['count'] ?? 0,
            placementsImported: $this->completed['placements']['count'] ?? 0,
            formsImported: $this->completed['forms']['count'] ?? 0,
            redirectsImported: $this->completed['routes']['count'] ?? 0,
            settingsImported: $this->completed['settings']['count'] ?? 0,
            releaseNo: $this->completed['releases']['releaseNo'] ?? null,
            referenceMultisetVerified: true,
            documentIdMap: $this->ids->all('document'),
            fileIdMap: $this->ids->all('file'),
            placementIdMap: $this->ids->all('placement'),
            formIdMap: $this->ids->all('form'),
        );
    }

    /** @return array{privateMedia: string, idMap: array<string, array<string, string>>, completedSections: array<string, array{count: int, releaseNo?: ?int}>, latestRevisions: array<string, array<string, int>>} */
    private function checkpoint(): array
    {
        $data = [
            'idMap' => $this->ids->toArray(),
            'completedSections' => $this->completed,
            'latestRevisions' => $this->latestRevisions,
        ];

        return $data + ['privateMedia' => $this->fingerprint($data)];
    }
}
