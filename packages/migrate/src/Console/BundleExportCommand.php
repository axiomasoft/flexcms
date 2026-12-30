<?php

declare(strict_types=1);

namespace FlexCMS\Migrate\Console;

use FlexCMS\Foundation\Context\ExecutionContext;
use FlexCMS\Migrate\SiteBundle\SiteBundleExporter;
use Illuminate\Console\Command;

/**
 * Exports the active site into a SHA-256-verified SiteBundle v2.0 archive.
 */
final class BundleExportCommand extends Command
{
    protected $signature = 'flex:bundle:export
        {output : Target .zip archive path}
        {--actor=00000000-0000-7000-8000-000000000000 : Actor UUID recorded on the migration job}
        {--json : Emit machine-readable JSON summary}';

    protected $description = 'Exports the active site into a portable SiteBundle v2.0 archive.';

    public function handle(SiteBundleExporter $exporter): int
    {
        if (! $this->laravel->bound(ExecutionContext::class)) {
            return $this->failWith('ExecutionContext is not bound for the target site.');
        }

        $outputPath = trim($this->argument('output'));
        if ($outputPath === '') {
            return $this->failWith('Output archive path is required.');
        }

        $rawActor = $this->option('actor');
        $actorId = is_string($rawActor) && trim($rawActor) !== ''
            ? trim($rawActor)
            : '00000000-0000-7000-8000-000000000000';

        $ctx = $this->laravel->make(ExecutionContext::class);
        $result = $exporter->exportToArchive($ctx, $outputPath, $actorId);

        $payload = [
            'ok' => true,
            'jobId' => $result['jobId'],
            'archivePath' => $result['archivePath'],
            'bundleDigest' => $result['manifest']->bundleDigest,
            'bundleVersion' => $result['manifest']->bundleVersion,
            'sourceSiteId' => $result['manifest']->sourceSiteId,
        ];

        if ($this->option('json') === true) {
            $this->output->writeln(json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        }

        $this->info("Exported SiteBundle v2 to {$result['archivePath']} (digest: {$result['manifest']->bundleDigest})");

        return self::SUCCESS;
    }

    private function failWith(string $message): int
    {
        if ($this->option('json') === true) {
            $this->output->writeln(json_encode(['ok' => false, 'error' => $message], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        } else {
            $this->error($message);
        }

        return self::FAILURE;
    }
}
