<?php

declare(strict_types=1);

namespace Flex\Bundle\SiteBundle;

use Closure;
use Flex\Bundle\Data\BundleJob;
use Flex\Bundle\Exceptions\BundleException;
use Flex\Bundle\Persistence\BundleJobRepository;

/** @internal One attempt only. On failure reload the last committed checkpoint from bnd_jobs. */
final class ImportProgress
{
    public readonly IdRemapper $ids;

    /** @var array<string, array<string, int>> */
    public array $latestRevisions = [];

    /** @var array<string, array{count: int, releaseNo?: ?int}> */
    private array $completed = [];

    /** @param  ?Closure(string): void  $afterSection */
    public function __construct(
        private readonly BundleJobRepository $jobs,
        private readonly BundleJob $job,
        private readonly string $digest,
        private readonly ?Closure $afterSection,
    ) {
        $raw = is_array($job->report['checkpoint'] ?? null) ? $job->report['checkpoint'] : [];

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
        $this->jobs->saveCheckpoint($this->job->jobId, $this->checkpoint());
    }

    /** @param Closure(): int $write */
    public function commitSection(string $section, Closure $write): void
    {
        if (isset($this->completed[$section])) {
            return;
        }

        $this->jobs->db()->transaction(function () use ($section, $write): void {
            $this->completed[$section] = ['count' => $write()];
            $this->jobs->saveCheckpoint($this->job->jobId, $this->checkpoint());
        });

        if ($this->afterSection instanceof Closure) {
            ($this->afterSection)($section);
        }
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
            'checkpoint' => $this->checkpoint(),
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

    /** @return array<string, mixed> */
    private function checkpoint(): array
    {
        return [
            'idMap' => $this->ids->toArray(),
            'completedSections' => $this->completed,
            'latestRevisions' => $this->latestRevisions,
        ];
    }
}
