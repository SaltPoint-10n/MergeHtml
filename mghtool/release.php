<?php

declare(strict_types=1);

namespace MergeHtml\Tool;

use FilesystemIterator;
use InvalidArgumentException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use function MergeHtml\Core\{
    absolutePath,
    canonicalPath,
    ensureDirectory,
    flattenSiteConfig,
    loadConfig,
    loadConfigJson,
    normalizeEndpoint,
    parseConfigBool,
    pathWithin,
    writeText
};
use const MergeHtml\Core\MGH_CONFIG_VER;

/**
 * リリースコンフィグセット（mghstudio/conf/releases/<name>.json）とサイト情報から、
 * そのまま公開サーバーへアップロードして稼働できる 1 フォルダ完結の公開パッケージを生成する。
 *
 * @param list<string> $args
 */
function releasePackage(Console $console, array $args): int
{
    $projectRoot = canonicalPath(dirname(__DIR__));
    $cwd = canonicalPath(getcwd() ?: $projectRoot);
    $force = false;
    $configArg = '';
    $outputArg = '';

    $count = count($args);
    for ($i = 0; $i < $count; ++$i) {
        $arg = $args[$i];
        if ($arg === '-f' || $arg === '--force') {
            $force = true;
        } elseif (str_starts_with($arg, '--config=')) {
            $configArg = trim(substr($arg, strlen('--config=')));
        } elseif (($arg === '--config' || $arg === '-c') && isset($args[$i + 1])) {
            $configArg = trim($args[++$i]);
        } elseif (str_starts_with($arg, '--output=')) {
            $outputArg = trim(substr($arg, strlen('--output=')));
        } elseif (($arg === '--output' || $arg === '-o') && isset($args[$i + 1])) {
            $outputArg = trim($args[++$i]);
        } elseif (str_starts_with($arg, '-')) {
            throw new InvalidArgumentException(t('release.unknownOption', ['arg' => $arg]));
        } elseif ($outputArg === '') {
            $outputArg = trim($arg);
        } else {
            throw new InvalidArgumentException(t('release.unexpectedArg', ['arg' => $arg]));
        }
    }

    if ($configArg === '') {
        throw new InvalidArgumentException(t('release.configRequired'));
    }

    $configPath = canonicalPath(absolutePath($cwd, $configArg));
    if (!is_file($configPath)) {
        throw new RuntimeException(t('release.configNotFound', ['path' => $configPath]));
    }
    $configDir = dirname($configPath);
    $releaseConfig = loadConfigJson($configPath);

    $releaseSec = isset($releaseConfig['release']) && is_array($releaseConfig['release']) ? $releaseConfig['release'] : [];
    $serverSec = isset($releaseConfig['server']) && is_array($releaseConfig['server']) ? $releaseConfig['server'] : [];
    $logSec = isset($releaseConfig['log']) && is_array($releaseConfig['log']) ? $releaseConfig['log'] : [];
    $lockSec = isset($releaseConfig['lock']) && is_array($releaseConfig['lock']) ? $releaseConfig['lock'] : [];

    $releaseName = trim((string) ($releaseSec['name'] ?? pathinfo($configPath, PATHINFO_FILENAME)));
    assertSafeReleaseSegment($releaseName, 'release.name');

    $releaseType = strtolower(trim((string) ($releaseSec['type'] ?? 'dynamic')));
    if (!in_array($releaseType, ['dynamic', 'static'], true)) {
        throw new InvalidArgumentException("Invalid release.type: $releaseType (expected 'dynamic' or 'static')");
    }
    if ($releaseType === 'static') {
        return releaseStaticPackage($console, $releaseConfig, $configDir, $projectRoot, $cwd, $releaseName, $outputArg, $force);
    }

    $httpsRedirect = array_key_exists('httpsRedirect', $releaseSec)
        ? parseConfigBool('release.httpsRedirect', $releaseSec['httpsRedirect'])
        : false;
    $defaultOrigin = rtrim(trim((string) ($serverSec['origin'] ?? '')), '/');
    if ($defaultOrigin !== '') {
        assertValidOriginUrl($defaultOrigin, 'server.origin');
    }
    $upperLevelAccess = array_key_exists('upperLevelAccess', $serverSec)
        ? parseConfigBool('server.upperLevelAccess', $serverSec['upperLevelAccess'])
        : false;
    $serverDataDir = trim((string) ($serverSec['dataDir'] ?? '../data'));
    if ($serverDataDir === '') {
        $serverDataDir = '../data';
    }

    $rawSites = $releaseConfig['sites'] ?? [];
    if (!is_array($rawSites) || $rawSites === []) {
        throw new InvalidArgumentException(t('release.sitesRequired'));
    }

    $resolvedSites = [];
    $seenIds = [];
    $defaultHosts = [];
    $needsExtendedFormat = false;

    foreach ($rawSites as $idx => $entry) {
        if (!is_array($entry) || empty($entry['siteDir']) || !is_string($entry['siteDir'])) {
            throw new InvalidArgumentException(t('release.siteDirRequired', ['idx' => $idx]));
        }
        $srcSiteDir = canonicalPath(absolutePath($configDir, $entry['siteDir']));
        $siteJsonPath = "$srcSiteDir/conf/mghsite.json";
        if (!is_file($siteJsonPath)) {
            throw new RuntimeException(t('release.siteConfigNotFound', ['path' => $siteJsonPath]));
        }
        $siteRaw = loadConfigJson($siteJsonPath);
        $siteFlat = flattenSiteConfig($siteRaw, $siteJsonPath);

        $siteId = isset($entry['id']) && is_string($entry['id']) && trim($entry['id']) !== ''
            ? trim($entry['id'])
            : basename($srcSiteDir);
        assertSafeReleaseSegment($siteId, "sites[$idx].id");
        if (isset($seenIds[$siteId])) {
            throw new InvalidArgumentException(t('release.duplicateSiteId', ['id' => $siteId]));
        }
        $seenIds[$siteId] = true;

        $enabled = array_key_exists('enabled', $entry) ? parseConfigBool("sites[$idx].enabled", $entry['enabled']) : true;
        $isDefault = array_key_exists('default', $entry) ? parseConfigBool("sites[$idx].default", $entry['default']) : false;
        $entryOrigin = isset($entry['origin']) && is_string($entry['origin']) && trim($entry['origin']) !== ''
            ? rtrim(trim($entry['origin']), '/')
            : $defaultOrigin;
        if ($entryOrigin === '') {
            throw new InvalidArgumentException(t('release.originRequired', ['idx' => $idx]));
        }
        assertValidOriginUrl($entryOrigin, "sites[$idx].origin");
        if ($isDefault) {
            $defaultHost = strtolower((string) (parse_url($entryOrigin, PHP_URL_HOST) ?? ''));
            if (isset($defaultHosts[$defaultHost])) {
                throw new InvalidArgumentException(t('release.duplicateDefaultSite', ['host' => $defaultHost]));
            }
            $defaultHosts[$defaultHost] = true;
        }

        $hasEndpointOverride = array_key_exists('endpoint', $entry) && $entry['endpoint'] !== null;
        $endpointOverride = $hasEndpointOverride ? normalizeEndpoint((string) $entry['endpoint']) : null;
        if (!$enabled || $isDefault || $hasEndpointOverride || ($defaultOrigin !== '' && $entryOrigin !== $defaultOrigin)) {
            $needsExtendedFormat = true;
        }

        $docRoot = canonicalPath(absolutePath(dirname($siteJsonPath), (string) ($siteFlat['docRoot'] ?? '..')));
        $resolvedSites[] = [
            'id' => $siteId,
            'srcSiteDir' => $srcSiteDir,
            'docRoot' => $docRoot,
            'enabled' => $enabled,
            'default' => $isDefault,
            'origin' => $entryOrigin,
            'endpointOverride' => $endpointOverride,
            'siteEndpoint' => $siteFlat['endpoint'],
        ];
    }

    $vendorAutoload = "$projectRoot/vendor/autoload.php";
    if (!is_file($vendorAutoload)) {
        throw new RuntimeException(t('release.vendorMissing'));
    }

    if ($outputArg !== '') {
        $output = canonicalPath(absolutePath($cwd, $outputArg));
    } elseif (!empty($releaseSec['outputDir']) && is_string($releaseSec['outputDir'])) {
        $output = canonicalPath(absolutePath($configDir, $releaseSec['outputDir']));
    } else {
        $output = canonicalPath("$projectRoot/dist/$releaseName");
    }

    if (pathWithin($projectRoot, $output) || preg_match('~^(?:[a-z]:|//[^/]+/[^/]+)?/$~i', $output)) {
        throw new InvalidArgumentException(t('release.outputDedicated'));
    }
    foreach ($resolvedSites as $site) {
        if (pathWithin($site['docRoot'], $output) || pathWithin($site['srcSiteDir'], $output)) {
            throw new InvalidArgumentException(t('release.outputConflictSite', ['path' => $output]));
        }
    }

    if (is_link($output)) {
        throw new InvalidArgumentException(t('release.outputNotReleaseDir', ['path' => $output]));
    }
    if (is_dir($output)) {
        if (!isSafeClearableReleaseDir($output)) {
            throw new InvalidArgumentException(t('release.outputNotReleaseDir', ['path' => $output]));
        }
        if (!$force && !$console->confirm(t('release.confirmClear', ['path' => $output]))) {
            $console->write(t('cli.processCanceled') . "\n");
            return 0;
        }
        removeReleaseDirectoryRecursive($output);
    }

    $console->write(t('release.start', ['name' => $releaseName]) . "\n");
    $fileCount = 0;

    // 1. mghserver 本体（app/mghcore, app/mghserver, app/vendor）
    $fileCount += copyReleaseDirectoryFiltered("$projectRoot/mghcore", "$output/app/mghcore");
    $fileCount += copyReleaseDirectoryFiltered("$projectRoot/vendor", "$output/app/vendor");
    ensureDirectory("$output/app/mghserver");
    foreach (['app.php', 'boot.php', 'web_content.php'] as $serverFile) {
        $src = "$projectRoot/mghserver/$serverFile";
        if (!is_file($src)) {
            throw new RuntimeException(t('release.serverFileMissing', ['path' => $src]));
        }
        if (!@copy($src, "$output/app/mghserver/$serverFile")) {
            throw new RuntimeException(t('release.copyFailed', ['path' => $src]));
        }
        ++$fileCount;
    }

    // 2. 公開対象サイトのコンテンツ・素材一式（runtime/・html/・隠しファイルは除外）
    ensureDirectory("$output/sites");
    ensureDirectory("$output/data");
    ensureDirectory("$output/logs");
    foreach ($resolvedSites as $site) {
        $siteDest = "$output/sites/{$site['id']}";
        ensureDirectory($siteDest);
        foreach (['conf', 'contents', 'template'] as $sub) {
            if (is_dir("{$site['srcSiteDir']}/$sub")) {
                $fileCount += copyReleaseDirectoryFiltered("{$site['srcSiteDir']}/$sub", "$siteDest/$sub");
            }
        }
        foreach (['favicon.svg', 'favicon.ico', 'favicon.png'] as $fav) {
            if (is_file("{$site['srcSiteDir']}/$fav")) {
                if (@copy("{$site['srcSiteDir']}/$fav", "$siteDest/$fav")) {
                    ++$fileCount;
                }
            }
        }
        ensureDirectory("$output/data/{$site['id']}");
    }

    // 3. 公開用 conf/mghserver.json を生成
    $logConfig = [
        'file' => (string) ($logSec['file'] ?? '../logs/mghserver.log'),
        'maxSize' => (int) ($logSec['maxSize'] ?? 1024000),
    ];
    $lockConfig = [
        'dir' => (string) ($lockSec['dir'] ?? '${dataDir}/locks'),
        'retryCount' => (int) ($lockSec['retryCount'] ?? 50),
        'waitTime' => (float) ($lockSec['waitTime'] ?? 0.2),
        'timeOut' => (float) ($lockSec['timeOut'] ?? 10),
    ];

    if ($needsExtendedFormat) {
        $serverSitesJson = [];
        foreach ($resolvedSites as $site) {
            $row = [
                'id' => $site['id'],
                'enabled' => $site['enabled'],
                'origin' => $site['origin'],
                'siteDir' => "../sites/{$site['id']}",
                'dataDir' => rtrim($serverDataDir, '/') . "/{$site['id']}",
            ];
            if ($site['endpointOverride'] !== null) {
                $row['endpoint'] = $site['endpointOverride'];
            }
            if (!empty($site['default'])) {
                $row['default'] = true;
            }
            $serverSitesJson[] = $row;
        }
        $serverJson = [
            'configVer' => MGH_CONFIG_VER,
            'server' => [
                'upperLevelAccess' => $upperLevelAccess,
            ],
            'sites' => $serverSitesJson,
            'log' => $logConfig,
            'lock' => $lockConfig,
        ];
    } else {
        $singleSite = count($resolvedSites) === 1 ? $resolvedSites[0] : null;
        $serverJson = [
            'configVer' => MGH_CONFIG_VER,
            'server' => [
                'origin' => $defaultOrigin !== '' ? $defaultOrigin : $resolvedSites[0]['origin'],
                'siteDir' => $singleSite !== null ? "../sites/{$singleSite['id']}" : '../sites',
                'dataDir' => $singleSite !== null ? rtrim($serverDataDir, '/') . "/{$singleSite['id']}" : $serverDataDir,
                'upperLevelAccess' => $upperLevelAccess,
            ],
            'log' => $logConfig,
            'lock' => $lockConfig,
        ];
    }

    writeText(
        "$output/conf/mghserver.json",
        json_encode($serverJson, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n"
    );
    ++$fileCount;

    // 4. 公開入口（public/index.php, public/.htaccess）とアクセス保護 .htaccess
    $denyHtaccess = <<<'HTACCESS'
<IfModule mod_authz_core.c>
    Require all denied
</IfModule>
<IfModule !mod_authz_core.c>
    Order allow,deny
    Deny from all
</IfModule>

HTACCESS;
    foreach (['conf', 'app', 'sites', 'data', 'logs'] as $privateDir) {
        writeText("$output/$privateDir/.htaccess", $denyHtaccess);
        ++$fileCount;
    }

    $httpsBlock = $httpsRedirect ? <<<'HTACCESS'
# HTTP → HTTPS リダイレクト
RewriteCond %{HTTPS} !=on
RewriteCond %{ENV:HTTPS} !^on$
RewriteRule ^ https://%{HTTP_HOST}%{REQUEST_URI} [R=301,L]

HTACCESS : '';

    $publicHtaccess = <<<HTACCESS
Options -Indexes
RewriteEngine On

# 隠しファイルへのアクセス遮断
RewriteRule (^|/)\\. - [F,L]

{$httpsBlock}# すべてのリクエストを index.php へ集約
RewriteRule ^ index.php [END]

HTACCESS;
    $publicIndexPhp = <<<'PHP'
<?php

declare(strict_types=1);

$mghHome = dirname(__DIR__);
require $mghHome . '/app/mghserver/boot.php';
MergeHtml\Server\boot($mghHome);

PHP;
    writeText("$output/public/.htaccess", $publicHtaccess);
    writeText("$output/public/index.php", $publicIndexPhp);
    $fileCount += 2;

    // パッケージ直下をそのまま公開ディレクトリに配置した場合の保護＋転送 .htaccess
    $rootHtaccess = <<<HTACCESS
Options -Indexes
RewriteEngine On

# 非公開ディレクトリ・隠しファイルへの直接アクセスを遮断
RewriteRule ^(?:conf|app|sites|data|logs)(?:/|$) - [F,L]
RewriteRule (^|/)\\. - [F,L]

{$httpsBlock}# すべての公開リクエストを public/index.php へ集約
RewriteCond %{REQUEST_URI} !^/public/index\.php$
RewriteRule ^ public/index.php [END]

HTACCESS;
    writeText("$output/.htaccess", $rootHtaccess);
    ++$fileCount;

    $console->write("output : $output\n");
    $console->write("sites  : " . count($resolvedSites) . "\n");
    $console->write("files  : $fileCount\n");
    $console->write(t('cli.processComplete') . "\n");
    return 0;
}

/**
 * release.type === "static" のリリースコンフィグセットから静的 HTML を出力する。
 * 出力先は常に outputDir/<サイト名>/ 配下に配置する。
 */
function releaseStaticPackage(
    Console $console,
    array $releaseConfig,
    string $configDir,
    string $projectRoot,
    string $cwd,
    string $releaseName,
    string $outputArg,
    bool $force
): int {
    $releaseSec = isset($releaseConfig['release']) && is_array($releaseConfig['release']) ? $releaseConfig['release'] : [];
    $staticSec = isset($releaseConfig['static']) && is_array($releaseConfig['static']) ? $releaseConfig['static'] : [];

    // 新形式 static.sites[] と旧単一形式 static.siteDir の双方を受け付ける
    $rawStaticSites = [];
    if (isset($staticSec['sites']) && is_array($staticSec['sites'])) {
        $rawStaticSites = $staticSec['sites'];
    } elseif (isset($staticSec['siteDir']) && is_string($staticSec['siteDir']) && trim($staticSec['siteDir']) !== '') {
        $rawStaticSites = [[
            'siteDir' => $staticSec['siteDir'],
            'mode' => $staticSec['mode'] ?? 'all',
            'groupId' => $staticSec['groupId'] ?? '',
            'targetId' => $staticSec['targetId'] ?? '',
        ]];
    }
    if ($rawStaticSites === []) {
        throw new InvalidArgumentException(t('release.sitesRequired'));
    }

    $pack = array_key_exists('pack', $staticSec)
        ? parseConfigBool('static.pack', $staticSec['pack'])
        : true;
    $clear = array_key_exists('clear', $staticSec)
        ? parseConfigBool('static.clear', $staticSec['clear'])
        : false;

    if ($outputArg !== '') {
        $output = canonicalPath(absolutePath($cwd, $outputArg));
    } elseif (!empty($releaseSec['outputDir']) && is_string($releaseSec['outputDir'])) {
        $output = canonicalPath(absolutePath($configDir, $releaseSec['outputDir']));
    } else {
        $output = canonicalPath("$projectRoot/dist/$releaseName");
    }

    if (pathWithin($projectRoot, $output) || preg_match('~^(?:[a-z]:|//[^/]+/[^/]+)?/$~i', $output)) {
        throw new InvalidArgumentException(t('release.outputDedicated'));
    }
    if (is_link($output)) {
        throw new InvalidArgumentException(t('release.outputNotReleaseDir', ['path' => $output]));
    }

    $resolvedEntries = [];
    $seenIds = [];
    foreach ($rawStaticSites as $idx => $entry) {
        if (!is_array($entry)) {
            throw new InvalidArgumentException(t('release.siteDirRequired', ['idx' => $idx]));
        }
        $siteDirRaw = trim((string) ($entry['siteDir'] ?? ''));
        if ($siteDirRaw === '') {
            throw new InvalidArgumentException(t('release.siteDirRequired', ['idx' => $idx]));
        }
        $srcSiteDir = canonicalPath(absolutePath($configDir, $siteDirRaw));
        $siteJsonPath = "$srcSiteDir/conf/mghsite.json";
        if (!is_file($siteJsonPath)) {
            throw new RuntimeException(t('release.siteConfigNotFound', ['path' => $siteJsonPath]));
        }
        $siteId = isset($entry['id']) && is_string($entry['id']) && trim($entry['id']) !== ''
            ? trim($entry['id'])
            : basename($srcSiteDir);
        assertSafeReleaseSegment($siteId, "static.sites[$idx].id");
        if (isset($seenIds[$siteId])) {
            throw new InvalidArgumentException(t('release.duplicateSiteId', ['id' => $siteId]));
        }
        $seenIds[$siteId] = true;

        $mode = strtolower(trim((string) ($entry['mode'] ?? 'all')));
        if (!in_array($mode, ['all', 'group', 'target'], true)) {
            throw new InvalidArgumentException("Invalid static.sites[$idx].mode: $mode (expected 'all', 'group', or 'target')");
        }
        $groupId = trim((string) ($entry['groupId'] ?? ''));
        $targetId = trim((string) ($entry['targetId'] ?? ''));
        if ($mode === 'group' && $groupId === '') {
            throw new InvalidArgumentException("static.sites[$idx].groupId is required when mode is \"group\".");
        }
        if ($mode === 'target' && $targetId === '') {
            throw new InvalidArgumentException("static.sites[$idx].targetId is required when mode is \"target\".");
        }

        $siteOutput = canonicalPath("$output/$siteId");
        if (is_link($siteOutput)) {
            throw new InvalidArgumentException(t('release.outputNotReleaseDir', ['path' => $siteOutput]));
        }
        [$config, $tables] = loadConfig(
            siteDir: $srcSiteDir,
            htmlOutputDir: $siteOutput
        );
        if (pathWithin($config['docRoot'], $siteOutput) || pathWithin($srcSiteDir, $siteOutput)) {
            throw new InvalidArgumentException(t('release.outputConflictSite', ['path' => $siteOutput]));
        }

        $flags = '';
        if ($mode === 'all') {
            $flags .= 'a';
        } elseif ($mode === 'group') {
            $flags .= 'g';
        }
        if ($pack) {
            $flags .= 'p';
        }
        if ($clear) {
            $flags .= 'c';
        }
        if ($force) {
            $flags .= 'f';
        }
        $parameter = $mode === 'group' ? $groupId : ($mode === 'target' ? $targetId : '');

        $resolvedEntries[] = [
            'id' => $siteId,
            'config' => $config,
            'tables' => $tables,
            'flags' => $flags,
            'parameter' => $parameter,
        ];
    }

    $console->write(t('release.start', ['name' => $releaseName]) . "\n");
    foreach ($resolvedEntries as $item) {
        mergePages($console, $item['config'], $item['tables'], $item['flags'], $item['parameter']);
    }

    $fileCount = 0;
    if (is_dir($output)) {
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($output, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::LEAVES_ONLY
        );
        foreach ($it as $entry) {
            if ($entry->isFile()) {
                ++$fileCount;
            }
        }
    }

    $console->write("output : $output\n");
    $console->write("sites  : " . count($resolvedEntries) . "\n");
    $console->write("files  : $fileCount\n");
    return 0;
}

function assertSafeReleaseSegment(string $value, string $label): void
{
    if ($value === '' || $value === '.' || $value === '..' || !preg_match('~^[A-Za-z0-9._-]+$~', $value)) {
        throw new InvalidArgumentException(t('release.invalidIdentifier', ['label' => $label, 'value' => $value]));
    }
}

function assertValidOriginUrl(string $origin, string $label): void
{
    $parts = parse_url($origin);
    if (!$parts || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true) || empty($parts['host'])) {
        throw new InvalidArgumentException(t('release.invalidOriginUrl', ['label' => $label, 'origin' => $origin]));
    }
}

function copyReleaseDirectoryFiltered(string $source, string $destination): int
{
    $source = rtrim(str_replace('\\', '/', $source), '/');
    ensureDirectory($destination);
    $copied = 0;
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );
    foreach ($iterator as $item) {
        $full = str_replace('\\', '/', $item->getPathname());
        $rel = ltrim(substr($full, strlen($source)), '/');
        $segments = explode('/', $rel);
        $skip = false;
        foreach ($segments as $seg) {
            if ($seg === '__pycache__' || $seg === 'runtime' || $seg === 'html'
                || str_starts_with($seg, '.') || str_ends_with($seg, '.pyc')) {
                $skip = true;
                break;
            }
        }
        if ($skip || $item->isLink()) {
            continue;
        }
        $target = "$destination/$rel";
        if ($item->isDir()) {
            ensureDirectory($target);
        } elseif ($item->isFile()) {
            ensureDirectory(dirname($target));
            if (!@copy($full, $target)) {
                throw new RuntimeException(t('release.copyFailed', ['path' => $full]));
            }
            ++$copied;
        }
    }
    return $copied;
}

function isSafeClearableReleaseDir(string $directory): bool
{
    if (is_link($directory) || !is_dir($directory)) {
        return false;
    }
    $entries = @scandir($directory);
    if ($entries === false) {
        return false;
    }
    $nonDot = array_values(array_diff($entries, ['.', '..']));
    if ($nonDot === []) {
        return true;
    }
    return is_file("$directory/conf/mghserver.json")
        && is_file("$directory/public/index.php")
        && is_file("$directory/app/mghserver/app.php");
}

function removeReleaseDirectoryRecursive(string $directory): void
{
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterator as $item) {
        if ($item->isDir() && !$item->isLink()) {
            if (!@rmdir($item->getPathname())) {
                throw new RuntimeException(t('release.removeDirFailed', ['path' => $item->getPathname()]));
            }
        } else {
            if (!@unlink($item->getPathname())) {
                throw new RuntimeException(t('release.removeFileFailed', ['path' => $item->getPathname()]));
            }
        }
    }
    if (!@rmdir($directory)) {
        throw new RuntimeException(t('release.removeDirFailed', ['path' => $directory]));
    }
}
