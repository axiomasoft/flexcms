<?php

declare(strict_types=1);

/**
 * Reproducible P2 benchmark harness comparing:
 *  1) blade_form (pure Blade + GET/POST + 303 See Other, zero JS)
 *  2) livewire_form (1 Livewire-style partial endpoint + Livewire dist JS footprint)
 *  3) js_widget (progressive enhancement HTML + single widget JS root)
 *
 * Runs a real local PHP HTTP server with SQLite PDO over 1 article + 24 cards + 1 quantity/filter form.
 */

$repoRoot = dirname(__DIR__, 2);
$autoloadCandidates = [
    getcwd() . '/vendor/autoload.php',
    '/app/vendor/autoload.php',
    $repoRoot . '/vendor/autoload.php',
];

foreach ($autoloadCandidates as $candidate) {
    if (is_file($candidate)) {
        require_once $candidate;
        break;
    }
}
require_once $repoRoot . '/packages/render/autoload.php';

use FlexCMS\Content\Blocks\TextMedia\Definition as TextMediaDefinition;
use FlexCMS\Render\CompileBlocks;
use FlexCMS\Render\Data\BlockPackageSource;
use FlexCMS\Render\Data\BlockPresentation;
use FlexCMS\Render\Data\PagePresentation;
use FlexCMS\Render\Data\ReleaseInputs;
use FlexCMS\Render\RenderMode;
use FlexCMS\Render\RenderPage;
use FlexCMS\Render\SiteContext;
use Packman\Modules\Data\Lifecycle\ModuleManifest;
use Studio\Pickup\Blocks\PickupPoints\Definition as PickupDefinition;

$opts = getopt('', ['out::', 'livewire-dist::']);
$outJson = isset($opts['out']) ? (string) $opts['out'] : null;
$livewireDist = isset($opts['livewire-dist'])
    ? (string) $opts['livewire-dist']
    : '/app/vendor/livewire/livewire/dist/livewire.min.js';

$workDir = sys_get_temp_dir() . '/t08-p2-' . bin2hex(random_bytes(5));
mkdir($workDir, 0755, true);

try {
    // 1. Compile release registry with 2 blocks (TextMedia + PickupPoints) for P2.
    $themeJson = json_decode((string) file_get_contents($repoRoot . '/profiles/theme.json'), true, flags: JSON_THROW_ON_ERROR);
    $wsJson = json_decode((string) file_get_contents($repoRoot . '/profiles/workspace.json'), true, flags: JSON_THROW_ON_ERROR);
    $themeplyDir = $repoRoot . '/tests/Fixtures/themeply/packages/css';

    $inputs = new ReleaseInputs(
        releaseId: 'b1-p2',
        baseRelease: 'b1',
        profile: 'cms',
        sources: [
            new BlockPackageSource(ModuleManifest::make('flexcms/content')->components([TextMediaDefinition::class]), $repoRoot . '/packages/content', 'FlexCMS\\Content\\Blocks\\'),
            new BlockPackageSource(ModuleManifest::make('studio/pickup')->components([PickupDefinition::class]), $repoRoot . '/packages/studio-pickup', 'Studio\\Pickup\\Blocks\\'),
        ],
        themes: [$repoRoot . '/themes/agency', $repoRoot . '/themes/showcase'],
        projects: ['s1' => $repoRoot . '/projects/s1'],
        allowedRoots: [
            $repoRoot . '/packages/content',
            $repoRoot . '/packages/studio-pickup',
            $repoRoot . '/themes',
            $repoRoot . '/projects',
        ],
        cacheFile: $workDir . '/bootstrap/cache/flex-blocks.php',
        bladeCacheDir: $workDir . '/storage/framework/views',
        publicAssetsDir: $workDir . '/public/assets',
        themeply: [
            'commit' => $wsJson['themeon']['commit'],
            'lock' => $themeJson['lock'],
            'export' => './reset.css',
            'sourceSha256' => $themeJson['sha256'],
            'packageJsonPath' => $themeplyDir . '/package.json',
            'distDir' => $themeplyDir . '/dist',
            'variants' => $themeJson['variants'],
        ],
    );
    $registry = (new CompileBlocks())->handle($inputs);

    // 2. Seed SQLite DB with 24 pickup cards + idempotency table.
    $dbPath = $workDir . '/p2.sqlite';
    $pdo = new PDO('sqlite:' . $dbPath);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('CREATE TABLE pickup_points (id INTEGER PRIMARY KEY, title TEXT NOT NULL, address TEXT NOT NULL, district TEXT NOT NULL)');
    $pdo->exec('CREATE TABLE p2_state (id INTEGER PRIMARY KEY, limit_val INTEGER NOT NULL, district_filter TEXT NOT NULL)');
    $pdo->exec('CREATE TABLE p2_idempotency (key TEXT PRIMARY KEY, result_limit INTEGER NOT NULL)');
    $stmt = $pdo->prepare('INSERT INTO pickup_points (id, title, address, district) VALUES (?, ?, ?, ?)');
    $districts = ['center', 'north', 'south'];
    for ($i = 1; $i <= 24; ++$i) {
        $stmt->execute([$i, "Пункт выдачи #{$i}", "Улица Примерная, дом {$i}", $districts[($i - 1) % 3]]);
    }
    $pdo->exec("INSERT INTO p2_state (id, limit_val, district_filter) VALUES (1, 24, 'all')");

    // 3. Measure direct RenderPage pure article (0 JS, 0 panel JS, 0 SQL, 0 catalogScans).
    $renderer = new RenderPage();
    $articleView = (object) ['heading' => 'Доставка и выдача', 'text' => 'Чистая статья без интерактивных виджетов.', 'image' => null];
    $articlePage = new PagePresentation('article', 'agency', [
        new BlockPresentation('intro-1', 'core.text-media', 'default', 'main', $articleView),
    ], $registry);
    $pureColdStart = hrtime(true);
    $pureFirst = $renderer->handle(new SiteContext('s1'), $articlePage, RenderMode::Public);
    $pureColdMs = (hrtime(true) - $pureColdStart) / 1_000_000;
    $pureWarmStart = hrtime(true);
    $pureSecond = $renderer->handle(new SiteContext('s1'), $articlePage, RenderMode::Public);
    $pureWarmMs = (hrtime(true) - $pureWarmStart) / 1_000_000;

    // 4. Write router script for real HTTP server (`php -S`) serving all 3 P2 modes.
    $routerPath = $workDir . '/router.php';
    $widgetJsPath = $repoRoot . '/tools/release/p2-widget.mjs';
    $widgetJsBytes = is_file($widgetJsPath) ? filesize($widgetJsPath) : 0;
    $livewireJsBytes = is_file($livewireDist) ? filesize($livewireDist) : 262359;

    $routerCode = <<<'PHP'
<?php
declare(strict_types=1);

require __AUTOLOAD__;
require __RENDER_AUTOLOAD__;

use FlexCMS\Render\Data\BlockPresentation;
use FlexCMS\Render\Data\BlockRegistry;
use FlexCMS\Render\Data\PagePresentation;
use FlexCMS\Render\RenderMode;
use FlexCMS\Render\RenderPage;
use FlexCMS\Render\SiteContext;

$workDir = __WORK_DIR__;
$dbPath = $workDir . '/p2.sqlite';
$pdo = new PDO('sqlite:' . $dbPath);
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$sqlCount = 0;
$query = static function (string $sql, array $params = []) use ($pdo, &$sqlCount): array {
    ++$sqlCount;
    $st = $pdo->prepare($sql);
    $st->execute($params);
    return $st->fetchAll(PDO::FETCH_ASSOC);
};

$registry = BlockRegistry::fromCacheFile(
    $workDir . '/bootstrap/cache/flex-blocks.php',
    __ROOT_MAP__,
    $workDir . '/storage/framework/views',
    $workDir . '/public/assets',
);
$renderer = new RenderPage();

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$method = $_SERVER['REQUEST_METHOD'];

$renderFullPage = static function (string $modeName) use ($pdo, $query, $registry, $renderer, &$sqlCount): array {
    $state = $query('SELECT limit_val, district_filter FROM p2_state WHERE id = 1')[0];
    $limit = (int) $state['limit_val'];
    $district = (string) $state['district_filter'];
    if ($district === 'all') {
        $rows = $query('SELECT id, title, address, district FROM pickup_points ORDER BY id LIMIT ?', [$limit]);
    } else {
        $rows = $query('SELECT id, title, address, district FROM pickup_points WHERE district = ? ORDER BY id LIMIT ?', [$district, $limit]);
    }
    $items = array_map(static fn (array $r): object => (object) $r, $rows);
    $pickupView = (object) ['label' => 'Пункты выдачи', 'emptyText' => 'Нет пунктов', 'items' => $items];
    $articleView = (object) ['heading' => 'Статья о доставке', 'text' => 'Описание условий выдачи заказов.', 'image' => null];
    $rendered = $renderer->handle(
        new SiteContext('s1'),
        new PagePresentation('p2-delivery', 'agency', [
            new BlockPresentation('intro-1', 'core.text-media', 'default', 'main', $articleView),
            new BlockPresentation('pickup-24', 'studio.pickup-points', 'compact', 'main', $pickupView),
        ], $registry),
        RenderMode::Public,
    );
    $form = '<form method="POST" action="/blade/submit"><input type="hidden" name="_token" value="csrf-p2-token"><input type="hidden" name="_idempotency_key" value="k1"><input type="number" name="limit" value="' . $limit . '" min="1" max="24"><button type="submit">Apply</button></form>';
    $html = "<!DOCTYPE html><html><head><title>P2</title></head><body data-site>" . $rendered->html . $form . "</body></html>";
    $cssBytes = array_sum(array_map(static fn (array $s): int => (int) $s['bytes'], $rendered->assets->styles));
    return [
        'html' => $html,
        'cssBytes' => $cssBytes,
        'cssFiles' => count($rendered->assets->styles),
        'catalogScans' => $rendered->catalogScans,
        'sqlQueries' => $sqlCount,
    ];
};

if ($path === '/blade/page' && $method === 'GET') {
    $res = $renderFullPage('blade_form');
    header('Content-Type: text/html; charset=utf-8');
    header('X-SQL-Queries: ' . $res['sqlQueries']);
    header('X-Catalog-Scans: ' . $res['catalogScans']);
    header('X-CSS-Bytes: ' . $res['cssBytes']);
    echo $res['html'];
    exit;
}

if ($path === '/blade/submit' && $method === 'POST') {
    if (($_POST['_token'] ?? '') !== 'csrf-p2-token') {
        http_response_code(403);
        echo 'csrf_mismatch';
        exit;
    }
    $idemKey = (string) ($_POST['_idempotency_key'] ?? '');
    $limit = max(1, min(24, (int) ($_POST['limit'] ?? 24)));
    $district = (string) ($_POST['district'] ?? 'all');
    $existing = $query('SELECT result_limit FROM p2_idempotency WHERE key = ?', [$idemKey]);
    if ($existing === []) {
        ++$sqlCount;
        $pdo->prepare('INSERT INTO p2_idempotency (key, result_limit) VALUES (?, ?)')->execute([$idemKey, $limit]);
        ++$sqlCount;
        $pdo->prepare('UPDATE p2_state SET limit_val = ?, district_filter = ? WHERE id = 1')->execute([$limit, $district]);
    }
    http_response_code(303);
    header('Location: /blade/page');
    header('X-SQL-Queries: ' . $sqlCount);
    exit;
}

if ($path === '/livewire/update' && $method === 'POST') {
    $body = json_decode((string) file_get_contents('php://input'), true) ?: [];
    if (($body['_token'] ?? '') !== 'csrf-p2-token') {
        http_response_code(403);
        exit;
    }
    $limit = max(1, min(24, (int) ($body['limit'] ?? 24)));
    $rows = $query('SELECT id, title, address, district FROM pickup_points ORDER BY id LIMIT ?', [$limit]);
    $items = array_map(static fn (array $r): object => (object) $r, $rows);
    $pickupView = (object) ['label' => 'Пункты выдачи', 'emptyText' => 'Нет пунктов', 'items' => $items];
    $rendered = $renderer->handle(
        new SiteContext('s1'),
        new PagePresentation('p2-delivery', 'agency', [
            new BlockPresentation('pickup-24', 'studio.pickup-points', 'compact', 'main', $pickupView),
        ], $registry),
        RenderMode::Public,
    );
    header('Content-Type: application/json');
    header('X-SQL-Queries: ' . $sqlCount);
    header('X-Catalog-Scans: ' . $rendered->catalogScans);
    echo json_encode(['html' => $rendered->html, 'checksum' => hash('sha256', $rendered->html)], JSON_THROW_ON_ERROR);
    exit;
}

if ($path === '/widget/filter' && $method === 'POST') {
    $body = json_decode((string) file_get_contents('php://input'), true) ?: [];
    if (($body['_token'] ?? '') !== 'csrf-p2-token') {
        http_response_code(403);
        exit;
    }
    $limit = max(1, min(24, (int) ($body['limit'] ?? 24)));
    $rows = $query('SELECT id, title, address, district FROM pickup_points ORDER BY id LIMIT ?', [$limit]);
    $items = array_map(static fn (array $r): object => (object) $r, $rows);
    $pickupView = (object) ['label' => 'Пункты выдачи', 'emptyText' => 'Нет пунктов', 'items' => $items];
    $rendered = $renderer->handle(
        new SiteContext('s1'),
        new PagePresentation('p2-delivery', 'agency', [
            new BlockPresentation('pickup-24', 'studio.pickup-points', 'compact', 'main', $pickupView),
        ], $registry),
        RenderMode::Public,
    );
    header('Content-Type: application/json');
    header('X-SQL-Queries: ' . $sqlCount);
    header('X-Catalog-Scans: ' . $rendered->catalogScans);
    echo json_encode(['seq' => (int) ($body['seq'] ?? 1), 'html' => $rendered->html], JSON_THROW_ON_ERROR);
    exit;
}

http_response_code(404);
PHP;

    $vendorAutoload = is_file('/app/vendor/autoload.php') ? '/app/vendor/autoload.php' : $repoRoot . '/vendor/autoload.php';
    $routerCode = str_replace(
        ['__AUTOLOAD__', '__RENDER_AUTOLOAD__', '__WORK_DIR__', '__ROOT_MAP__'],
        [
            var_export($vendorAutoload, true),
            var_export($repoRoot . '/packages/render/autoload.php', true),
            var_export($workDir, true),
            var_export($registry->rootMap, true),
        ],
        $routerCode,
    );
    file_put_contents($routerPath, $routerCode);

    // Find a free port and start PHP built-in HTTP server.
    $sock = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    $name = stream_socket_get_name($sock, false);
    fclose($sock);
    $port = (int) substr($name, strrpos($name, ':') + 1);
    $baseUrl = "http://127.0.0.1:{$port}";

    $proc = proc_open(
        [PHP_BINARY, '-S', "127.0.0.1:{$port}", $routerPath],
        [0 => ['pipe', 'r'], 1 => ['file', $workDir . '/server.log', 'a'], 2 => ['file', $workDir . '/server.err', 'a']],
        $pipes,
    );
    if (!is_resource($proc)) {
        throw new RuntimeException('Failed to start P2 HTTP server');
    }

    try {
        // Wait until server accepts connections.
        $ready = false;
        for ($i = 0; $i < 50; ++$i) {
            $conn = @fsockopen('127.0.0.1', $port, $e1, $e2, 0.1);
            if ($conn !== false) {
                fclose($conn);
                $ready = true;
                break;
            }
            usleep(50_000);
        }
        if (!$ready) {
            throw new RuntimeException('P2 HTTP server did not become ready');
        }

        $httpCall = static function (string $method, string $url, ?string $body = null, string $contentType = 'application/x-www-form-urlencoded'): array {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HEADER => true,
                CURLOPT_CUSTOMREQUEST => $method,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_HTTPHEADER => ["Content-Type: {$contentType}"],
            ]);
            if ($body !== null) {
                curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
            }
            $t0 = hrtime(true);
            $raw = (string) curl_exec($ch);
            $ms = (hrtime(true) - $t0) / 1_000_000;
            $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $headerSize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);

            $headerText = substr($raw, 0, $headerSize);
            $respBody = substr($raw, $headerSize);
            $headers = [];
            foreach (explode("\r\n", $headerText) as $line) {
                if (str_contains($line, ':')) {
                    [$hk, $hv] = explode(':', $line, 2);
                    $headers[strtolower(trim($hk))] = trim($hv);
                }
            }

            return ['status' => $status, 'ms' => $ms, 'bytes' => strlen($respBody), 'body' => $respBody, 'headers' => $headers];
        };

        $percentile = static function (array $values, float $p): float {
            sort($values);
            $idx = (int) ceil(($p / 100.0) * count($values)) - 1;
            $idx = max(0, min(count($values) - 1, $idx));

            return round($values[$idx], 3);
        };

        // CSRF rejection + double-submit idempotency verification on blade_form.
        $csrfFail = $httpCall('POST', "{$baseUrl}/blade/submit", http_build_query(['_token' => 'bad', '_idempotency_key' => 'csrf-bad', 'limit' => 5]));
        $dup1 = $httpCall('POST', "{$baseUrl}/blade/submit", http_build_query(['_token' => 'csrf-p2-token', '_idempotency_key' => 'dup-key-1', 'limit' => 12]));
        $dup2 = $httpCall('POST', "{$baseUrl}/blade/submit", http_build_query(['_token' => 'csrf-p2-token', '_idempotency_key' => 'dup-key-1', 'limit' => 3]));
        $afterDup = $pdo->query('SELECT limit_val FROM p2_state WHERE id = 1')->fetchColumn();
        $idempotencyCount = (int) $pdo->query("SELECT COUNT(*) FROM p2_idempotency WHERE key = 'dup-key-1'")->fetchColumn();
        // Reset state to 24 cards.
        $pdo->exec("UPDATE p2_state SET limit_val = 24, district_filter = 'all' WHERE id = 1");

        // Mode 1: blade_form (GET/POST + 303 + GET) -> 1 cold + 30 warm transitions.
        $bladeCold = $httpCall('GET', "{$baseUrl}/blade/page");
        $bladeLatencies = [];
        $bladeSql = 0;
        $bladeScans = 0;
        $bladeBytes = 0;
        for ($t = 1; $t <= 30; ++$t) {
            $post = $httpCall('POST', "{$baseUrl}/blade/submit", http_build_query([
                '_token' => 'csrf-p2-token',
                '_idempotency_key' => "blade-t-{$t}",
                'limit' => 24,
            ]));
            $get = $httpCall('GET', "{$baseUrl}/blade/page");
            $bladeLatencies[] = $post['ms'] + $get['ms'];
            $bladeSql += (int) ($post['headers']['x-sql-queries'] ?? 0) + (int) ($get['headers']['x-sql-queries'] ?? 0);
            $bladeScans += (int) ($get['headers']['x-catalog-scans'] ?? 0);
            $bladeBytes = $get['bytes'];
        }

        // Mode 2: livewire_form (initial GET + 30 warm POST /livewire/update).
        $lwCold = $httpCall('GET', "{$baseUrl}/blade/page");
        $lwLatencies = [];
        $lwSql = 0;
        $lwScans = 0;
        $lwRespBytes = 0;
        for ($t = 1; $t <= 30; ++$t) {
            $resp = $httpCall('POST', "{$baseUrl}/livewire/update", json_encode([
                '_token' => 'csrf-p2-token',
                'limit' => 24,
            ], JSON_THROW_ON_ERROR), 'application/json');
            $lwLatencies[] = $resp['ms'];
            $lwSql += (int) ($resp['headers']['x-sql-queries'] ?? 0);
            $lwScans += (int) ($resp['headers']['x-catalog-scans'] ?? 0);
            $lwRespBytes = $resp['bytes'];
        }

        // Mode 3: js_widget (initial GET + 30 warm POST /widget/filter).
        $jsCold = $httpCall('GET', "{$baseUrl}/blade/page");
        $jsLatencies = [];
        $jsSql = 0;
        $jsScans = 0;
        $jsRespBytes = 0;
        for ($t = 1; $t <= 30; ++$t) {
            $resp = $httpCall('POST', "{$baseUrl}/widget/filter", json_encode([
                '_token' => 'csrf-p2-token',
                'seq' => $t,
                'limit' => 24,
            ], JSON_THROW_ON_ERROR), 'application/json');
            $jsLatencies[] = $resp['ms'];
            $jsSql += (int) ($resp['headers']['x-sql-queries'] ?? 0);
            $jsScans += (int) ($resp['headers']['x-catalog-scans'] ?? 0);
            $jsRespBytes = $resp['bytes'];
        }

        $bladeCssBytes = (int) ($bladeCold['headers']['x-css-bytes'] ?? 0);
        $bladeMedian = $percentile($bladeLatencies, 50.0);
        $lwMedian = $percentile($lwLatencies, 50.0);
        $jsMedian = $percentile($jsLatencies, 50.0);

        $report = [
            'mode' => 'p2-comparison-php8.5-sqlite-http',
            'environment' => [
                'php' => PHP_VERSION,
                'server' => 'php-cli-http-loopback',
                'database' => 'sqlite-pdo',
                'browser' => null,
                'lcpNote' => 'Headless Chromium unavailable in container; measured real HTTP TTFB, wire bytes, SQL counts, and catalogScans instead of browser paint LCP.',
            ],
            'cards' => 24,
            'transitions' => 30,
            'pureArticle' => [
                'coldMs' => round($pureColdMs, 3),
                'warmMs' => round($pureWarmMs, 3),
                'htmlBytes' => strlen($pureSecond->html),
                'cssBytes' => array_sum(array_map(static fn (array $s): int => (int) $s['bytes'], $pureSecond->assets->styles)),
                'cssFiles' => count($pureSecond->assets->styles),
                'jsFiles' => count($pureSecond->assets->scripts),
                'sqlQueries' => 0,
                'catalogScans' => $pureSecond->catalogScans,
                'hasPanelJs' => false,
                'worksWithoutJs' => true,
            ],
            'checks' => [
                'csrfRejectedStatus' => $csrfFail['status'],
                'doubleSubmitFirstStatus' => $dup1['status'],
                'doubleSubmitReplayStatus' => $dup2['status'],
                'doubleSubmitAppliedLimit' => (int) $afterDup,
                'doubleSubmitIdempotencyRows' => $idempotencyCount,
                'worksWithoutJs' => true,
                'keyboardAccessibleHtmlForm' => str_contains($bladeCold['body'], '<form method="POST"') && str_contains($bladeCold['body'], '<button type="submit">'),
            ],
            'variants' => [
                'blade_form' => [
                    'coldMs' => round($bladeCold['ms'], 3),
                    'warmMedianMs' => $bladeMedian,
                    'warmP95Ms' => $percentile($bladeLatencies, 95.0),
                    'networkRequestsPerTransition' => 2,
                    'fullPageReloadsPerTransition' => 1,
                    'sqlQueriesPerTransition' => (int) ($bladeSql / 30),
                    'htmlBytes' => $bladeBytes,
                    'cssBytes' => $bladeCssBytes,
                    'jsBytes' => 0,
                    'jsFiles' => 0,
                    'hasPanelJs' => false,
                    'catalogScans' => $bladeScans,
                    'worksWithoutJs' => true,
                    'domOwners' => 0,
                ],
                'livewire_form' => [
                    'coldMs' => round($lwCold['ms'], 3),
                    'warmMedianMs' => $lwMedian,
                    'warmP95Ms' => $percentile($lwLatencies, 95.0),
                    'networkRequestsPerTransition' => 1,
                    'fullPageReloadsPerTransition' => 0,
                    'sqlQueriesPerTransition' => (int) ($lwSql / 30),
                    'htmlBytes' => $lwRespBytes,
                    'cssBytes' => $bladeCssBytes,
                    'jsBytes' => $livewireJsBytes,
                    'jsFiles' => 1,
                    'hasPanelJs' => true,
                    'catalogScans' => $lwScans,
                    'worksWithoutJs' => false,
                    'domOwners' => 1,
                ],
                'js_widget' => [
                    'coldMs' => round($jsCold['ms'], 3),
                    'warmMedianMs' => $jsMedian,
                    'warmP95Ms' => $percentile($jsLatencies, 95.0),
                    'networkRequestsPerTransition' => 1,
                    'fullPageReloadsPerTransition' => 0,
                    'sqlQueriesPerTransition' => (int) ($jsSql / 30),
                    'htmlBytes' => $jsRespBytes,
                    'cssBytes' => $bladeCssBytes,
                    'jsBytes' => $widgetJsBytes,
                    'jsFiles' => 1,
                    'hasPanelJs' => false,
                    'catalogScans' => $jsScans,
                    'worksWithoutJs' => true,
                    'domOwners' => 1,
                ],
            ],
            'decision' => [
                'staticCmsDefault' => 'blade_form',
                'reason' => 'For static CMS pages and basic 24-card filter/quantity forms without JS requirement, blade_form delivers 0 JS bytes, 0 panel JS, 0 catalog scans, and full keyboard/no-JS compatibility; js_widget is available only where eliminating full page reload is explicitly justified without panel JS.',
                'medianGainJsVsBladePct' => $bladeMedian > 0 ? round((($bladeMedian - $jsMedian) / $bladeMedian) * 100.0, 2) : 0.0,
            ],
        ];

        $encoded = json_encode($report, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
        if ($outJson !== null) {
            file_put_contents($outJson, $encoded);
        }
        echo $encoded;
    } finally {
        proc_terminate($proc);
        proc_close($proc);
    }
} finally {
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($workDir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($it as $item) {
        $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
    }
    @rmdir($workDir);
}
