<?php

declare(strict_types=1);

use FlexQa\Architecture\ArchitectureMetrics;

require_once __DIR__.'/../../vendor/autoload.php';
require_once __DIR__.'/architecture/MethodDepth.php';
require_once __DIR__.'/architecture/SourceMetrics.php';
require_once __DIR__.'/architecture/History.php';
require_once __DIR__.'/architecture/ArchitectureMetrics.php';

$options = getopt('', ['history:', 'baseline:'], $next);
if ($options === false || $next !== count($_SERVER['argv']) || count($options) !== $next - 1) {
    throw new InvalidArgumentException('Usage: php tools/qa/architecture.php [--history=log.tsv] [--baseline=previous.json]');
}
$read = static function (mixed $file): string {
    if (! is_string($file) || ! is_file($file) || ! is_readable($file)) {
        throw new InvalidArgumentException('Expected readable input file');
    }
    $content = file_get_contents($file);
    if ($content === false || trim($content) === '') {
        throw new InvalidArgumentException("Invalid input: $file");
    }

    return $content;
};
$report = ArchitectureMetrics::collect(isset($options['history']) ? $read($options['history']) : '');
if (isset($options['baseline'])) {
    $previous = json_decode($read($options['baseline']), true, flags: JSON_THROW_ON_ERROR);
    if (! is_array($previous)) {
        throw new InvalidArgumentException('Expected JSON report');
    }
    $report['delta'] = ArchitectureMetrics::delta($previous, $report);
}
echo json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)."\n";
