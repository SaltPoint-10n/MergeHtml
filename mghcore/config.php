<?php

declare(strict_types=1);

namespace MergeHtml\Core;

use RuntimeException;

const MGH_SYSTEM_VER = '2.1.0';
const MGH_CONFIG_VER = '2.1.0';
const MGH_COMPAT_CONFIG_VERS = ['2.0.0'];

const DEFAULT_TABLET_MAX_WIDTH = 1024;
const DEFAULT_MOBILE_MAX_WIDTH = 767;

const BOOLEAN_CONFIG_KEYS = [
    'convImgPath',
    'convBackgroundPath',
    'convHrefPath',
    'convUrlPath',
    'convAbsolutePath',
    'useCookieCounter',
    'commaSeparate',
    'ipRestriction',
    'upperLevelAccess',
    'writeState',
];

/**
 * 指定された configVer がサポート対象（最新または互換対象旧バージョン）か判定する。
 */
function isSupportedConfigVersion(string $ver): bool
{
    return $ver === MGH_CONFIG_VER || in_array($ver, MGH_COMPAT_CONFIG_VERS, true);
}

/**
 * 指定された configVer が互換対象の旧バージョンか判定する。
 */
function isLegacyConfigVersion(string $ver): bool
{
    return in_array($ver, MGH_COMPAT_CONFIG_VERS, true);
}

/**
 * 設定 JSON の configVer がサポート対象（MGH_CONFIG_VER または互換旧バージョン）と一致することを検証する。
 *
 * @throws RuntimeException configVer が未記載またはサポート外バージョンの場合。
 */
function assertConfigVersion(array $data, string $path): void
{
    if (!array_key_exists('configVer', $data) || !is_string($data['configVer']) || $data['configVer'] === '') {
        throw new RuntimeException("Unsupported configVer in $path: expected " . MGH_CONFIG_VER . ', got (missing)');
    }
    if (!isSupportedConfigVersion($data['configVer'])) {
        $expected = implode(' or ', array_merge([MGH_CONFIG_VER], MGH_COMPAT_CONFIG_VERS));
        throw new RuntimeException("Unsupported configVer in $path: expected $expected, got " . $data['configVer']);
    }
}

/**
 * 設定 JSON を読み込み、configVer を検証して連想配列を返す。
 */
function loadConfigJson(string $path): array
{
    $data = loadJson($path);
    assertConfigVersion($data, $path);
    return $data;
}

/**
 * mghserver.json のパスを解決する。
 * 環境変数 MGH_SERVER_CONFIG → $mghHome または環境変数 MGH_HOME 配下の conf/ → パッケージ直下の conf/ の順に解決する。
 */
function resolveServerConfigPath(?string $mghRoot = null, ?string $mghHome = null): string
{
    $root = rtrim(str_replace('\\', '/', $mghRoot ?: dirname(__DIR__)), '/');
    $homeEnv = getenv('MGH_HOME');
    $home = $mghHome !== null && $mghHome !== ''
        ? rtrim(str_replace('\\', '/', $mghHome), '/')
        : ($homeEnv !== false && $homeEnv !== '' ? rtrim(str_replace('\\', '/', $homeEnv), '/') : null);

    $envVal = getenv('MGH_SERVER_CONFIG');
    if ($envVal !== false && $envVal !== '') {
        return canonicalPath($envVal);
    }
    if ($home !== null) {
        $homeCandidate = "$home/conf/mghserver.json";
        if (is_file($homeCandidate)) {
            return canonicalPath($homeCandidate);
        }
    }
    return canonicalPath("$root/conf/mghserver.json");
}

/**
 * パッケージ側設定ファイル（mghserver.json）のパスを返す。
 *
 * @return array{server: string}
 */
function resolvePackageConfigPaths(?string $mghRoot = null, ?string $mghHome = null): array
{
    return [
        'server' => resolveServerConfigPath($mghRoot, $mghHome),
    ];
}

/**
 * サイトのエンドポイント文字列を正規化する（空文字または先頭 "/" 付き・末尾 "/" なし）。
 */
function normalizeEndpoint(string $endpoint): string
{
    $trimmed = trim(str_replace('\\', '/', $endpoint));
    if ($trimmed === '' || $trimmed === '/') {
        return '';
    }
    return '/' . trim($trimmed, '/');
}

/**
 * origin と endpoint からサイトの公開 URL（webRoot）を合成する。
 */
function buildWebRoot(string $origin, string $endpoint): string
{
    $base = rtrim(trim($origin), '/');
    if ($base === '') {
        return '';
    }
    return $base . normalizeEndpoint($endpoint);
}

/**
 * mghserver.json / mghstudio.json の実行制御設定（upperLevelAccess・log・lock）を内部キーへ展開する。
 */
function flattenRuntimeControlConfig(array $raw): array
{
    $out = [];
    $server = isset($raw['server']) && is_array($raw['server']) ? $raw['server'] : [];
    $workspace = isset($raw['workspace']) && is_array($raw['workspace']) ? $raw['workspace'] : [];
    $log = isset($raw['log']) && is_array($raw['log']) ? $raw['log'] : [];
    $lock = isset($raw['lock']) && is_array($raw['lock']) ? $raw['lock'] : [];

    if (array_key_exists('upperLevelAccess', $server)) {
        $out['upperLevelAccess'] = $server['upperLevelAccess'];
    } elseif (array_key_exists('upperLevelAccess', $workspace)) {
        $out['upperLevelAccess'] = $workspace['upperLevelAccess'];
    }

    if (array_key_exists('file', $log)) {
        $out['logFile'] = (string) $log['file'];
    }
    if (array_key_exists('maxSize', $log)) {
        $out['logFileMaxSize'] = (int) $log['maxSize'];
    }

    if (array_key_exists('dir', $lock)) {
        $out['lockFilePath'] = (string) $lock['dir'];
    }
    if (array_key_exists('retryCount', $lock)) {
        $out['lockRetryCount'] = (int) $lock['retryCount'];
    }
    if (array_key_exists('waitTime', $lock)) {
        $out['lockWaitTime'] = (float) $lock['waitTime'];
    }
    if (array_key_exists('timeOut', $lock)) {
        $out['lockTimeOut'] = (float) $lock['timeOut'];
    }

    return $out;
}

/**
 * 階層化 mghsite.json をコア描画エンジンが参照する内部設定配列へ展開する。
 */
function flattenSiteConfig(array $raw, string $path = 'mghsite.json'): array
{
    if (!isset($raw['site']) || !is_array($raw['site'])) {
        throw new RuntimeException("Expected 'site' object in $path");
    }

    $site = $raw['site'];
    $pathConvert = isset($raw['pathConvert']) && is_array($raw['pathConvert']) ? $raw['pathConvert'] : [];
    $replaceWord = isset($raw['replaceWord']) && is_array($raw['replaceWord']) ? $raw['replaceWord'] : [];
    $counter = isset($raw['counter']) && is_array($raw['counter']) ? $raw['counter'] : [];
    $banner = isset($raw['banner']) && is_array($raw['banner']) ? $raw['banner'] : [];
    $accessReport = isset($raw['accessReport']) && is_array($raw['accessReport']) ? $raw['accessReport'] : [];
    $responsive = isset($raw['responsive']) && is_array($raw['responsive']) ? $raw['responsive'] : [];

    $mobileMaxWidth = isset($responsive['mobileMaxWidth']) && is_int($responsive['mobileMaxWidth']) && $responsive['mobileMaxWidth'] > 0
        ? $responsive['mobileMaxWidth']
        : DEFAULT_MOBILE_MAX_WIDTH;
    $tabletMaxWidth = isset($responsive['tabletMaxWidth']) && is_int($responsive['tabletMaxWidth']) && $responsive['tabletMaxWidth'] > $mobileMaxWidth
        ? $responsive['tabletMaxWidth']
        : max(DEFAULT_TABLET_MAX_WIDTH, $mobileMaxWidth + 1);
    $responsiveEnabled = array_key_exists('enabled', $responsive) ? (bool) $responsive['enabled'] : true;

    $excludeRaw = $accessReport['excludeContents'] ?? [];
    if (is_array($excludeRaw)) {
        $excludeStr = implode(',', array_values(array_filter(array_map(
            static fn (mixed $item): string => trim((string) $item),
            $excludeRaw
        ), static fn (string $item): bool => $item !== '')));
    } else {
        $excludeStr = trim((string) $excludeRaw);
    }

    return [
        'endpoint' => normalizeEndpoint((string) ($site['endpoint'] ?? '')),
        'topPage' => (string) ($site['topPage'] ?? '/index.html'),
        'docRoot' => (string) ($site['docRoot'] ?? '..'),
        'webAssetRoot' => (string) ($site['webAssetRoot'] ?? ''),
        'tableFile' => (string) ($site['tableFile'] ?? 'mghtable.json'),
        'template' => (string) ($site['template'] ?? ''),
        'templateTablet' => (string) ($site['templateTablet'] ?? ''),
        'templateMobile' => (string) ($site['templateMobile'] ?? ''),
        'defaultTitle' => (string) ($site['defaultTitle'] ?? ''),
        'docTypeRule' => (string) ($site['docTypeRule'] ?? ''),
        'writeState' => $site['writeState'] ?? true,

        'responsiveEnabled' => $responsiveEnabled,
        'tabletMaxWidth' => $tabletMaxWidth,
        'mobileMaxWidth' => $mobileMaxWidth,

        'convImgPath' => $pathConvert['img'] ?? true,
        'convBackgroundPath' => $pathConvert['background'] ?? true,
        'convHrefPath' => $pathConvert['href'] ?? true,
        'convUrlPath' => $pathConvert['url'] ?? true,
        'convAbsolutePath' => $pathConvert['absolute'] ?? false,

        'replaceWord' => $replaceWord,

        'accessCounter' => (string) ($counter['file'] ?? ''),
        'useCookieCounter' => $counter['useCookie'] ?? true,
        'ipRestriction' => $counter['ipRestriction'] ?? true,
        'commaSeparate' => $counter['commaSeparate'] ?? true,
        'fixedNumber' => (int) ($counter['fixedNumber'] ?? 9),

        'bannerCounterFile' => (string) ($banner['counterFile'] ?? ''),

        'accessLogFile' => (string) ($accessReport['logFile'] ?? ''),
        'accessLogCount' => (int) ($accessReport['logCount'] ?? 31),
        'accessReportFile' => (string) ($accessReport['reportFile'] ?? ''),
        'accessReportSumDays' => (int) ($accessReport['sumDays'] ?? 7),
        'accessReportNotSumContent' => $excludeStr,
    ];
}

/**
 * 指定ディレクトリから単一サイトまたは複数サイト（親フォルダ）を自動判別して返す。
 *
 * - 直下に conf/mghsite.json がある場合: 単一サイトとしてその 1 件のみ返す。
 * - 直下にない場合: 子ディレクトリ <child>/conf/mghsite.json をすべて検出して返す。
 *   $baseDataDir が指定されている場合、複数サイト時は <baseDataDir>/<child> を割り当てる。
 *
 * @return list<array{id: string, siteDir: string, configPath: string, dataDir: ?string}>
 */
function discoverSitesFromDir(string $dir, ?string $baseDataDir = null): array
{
    $canonDir = canonicalPath($dir);
    if (!is_dir($canonDir)) {
        return [];
    }
    $cleanDataDir = ($baseDataDir !== null && $baseDataDir !== '') ? canonicalPath($baseDataDir) : null;

    $directConfig = "$canonDir/conf/mghsite.json";
    if (is_file($directConfig)) {
        return [[
            'id' => basename($canonDir),
            'siteDir' => $canonDir,
            'configPath' => canonicalPath($directConfig),
            'dataDir' => $cleanDataDir,
        ]];
    }

    $entries = @scandir($canonDir) ?: [];
    sort($entries, SORT_STRING);
    $found = [];
    foreach ($entries as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $subDir = "$canonDir/$entry";
        $subConfig = "$subDir/conf/mghsite.json";
        if (is_dir($subDir) && is_file($subConfig)) {
            $found[] = [
                'id' => $entry,
                'siteDir' => canonicalPath($subDir),
                'configPath' => canonicalPath($subConfig),
                'dataDir' => $cleanDataDir !== null ? canonicalPath("$cleanDataDir/$entry") : null,
            ];
        }
    }
    return $found;
}

/**
 * mghserver.json（基本形式：server.siteDir / 拡張形式：sites 配列）と起動時上書きから、
 * 配信対象サイトの解決済み一覧を構築する。
 *
 * @return list<array{
 *     id: string,
 *     enabled: bool,
 *     default: bool,
 *     origin: string,
 *     endpoint: string,
 *     endpointOverride: ?string,
 *     webRoot: string,
 *     siteDir: string,
 *     configPath: string,
 *     dataDir: ?string,
 *     serverDir: string,
 *     runtimeControl: array
 * }>
 */
function resolveServerSites(
    array $serverConfig,
    string $serverConfigDir,
    ?string $overrideSiteDir = null,
    ?string $overrideOrigin = null
): array {
    $dir = rtrim(str_replace('\\', '/', $serverConfigDir), '/');
    assertConfigVersion($serverConfig, "$dir/mghserver.json");

    $serverSection = isset($serverConfig['server']) && is_array($serverConfig['server']) ? $serverConfig['server'] : [];
    $runtimeControl = flattenRuntimeControlConfig($serverConfig);

    $envOrigin = getenv('MGH_SERVER_ORIGIN');
    $effectiveOriginOverride = ($overrideOrigin !== null && $overrideOrigin !== '')
        ? $overrideOrigin
        : ($envOrigin !== false && $envOrigin !== '' ? $envOrigin : null);
    $defaultOrigin = $effectiveOriginOverride ?? (string) ($serverSection['origin'] ?? '');

    $envSiteDir = getenv('MGH_SITE_DIR');
    $effectiveSiteDirOverride = ($overrideSiteDir !== null && $overrideSiteDir !== '')
        ? $overrideSiteDir
        : ($envSiteDir !== false && $envSiteDir !== '' ? $envSiteDir : null);

    $baseDataDir = null;
    if (!empty($serverSection['dataDir']) && is_string($serverSection['dataDir'])) {
        $baseDataDir = canonicalPath(absolutePath($dir, $serverSection['dataDir']));
    }

    $buildEntry = static function (
        string $id,
        bool $enabled,
        string $origin,
        string $siteDir,
        string $configPath,
        ?string $dataDir,
        ?string $endpointOverride,
        bool $default = false
    ) use ($dir, $runtimeControl): array {
        $siteRaw = loadConfigJson($configPath);
        $siteFlat = flattenSiteConfig($siteRaw, $configPath);
        $endpoint = $endpointOverride !== null ? normalizeEndpoint($endpointOverride) : $siteFlat['endpoint'];
        $webRoot = buildWebRoot($origin, $endpoint);
        return [
            'id' => $id,
            'enabled' => $enabled,
            'default' => $default,
            'origin' => rtrim(trim($origin), '/'),
            'endpoint' => $endpoint,
            'endpointOverride' => $endpointOverride !== null ? normalizeEndpoint($endpointOverride) : null,
            'webRoot' => $webRoot,
            'siteDir' => $siteDir,
            'configPath' => $configPath,
            'dataDir' => $dataDir,
            'serverDir' => $dir,
            'runtimeControl' => $runtimeControl,
        ];
    };

    // 起動時の --site / MGH_SITE_DIR 上書きがある場合は最優先で単一または複数サイトを解決する。
    if ($effectiveSiteDirOverride !== null) {
        $cwd = getcwd() ?: $dir;
        $resolvedOverride = canonicalPath(absolutePath($cwd, $effectiveSiteDirOverride));
        $discovered = discoverSitesFromDir($resolvedOverride, $baseDataDir);
        $originForOverride = $defaultOrigin;
        if ($originForOverride === '' && isset($serverConfig['sites']) && is_array($serverConfig['sites'])) {
            foreach ($serverConfig['sites'] as $row) {
                if (is_array($row) && !empty($row['origin']) && is_string($row['origin'])) {
                    $originForOverride = $row['origin'];
                    break;
                }
            }
        }
        $results = [];
        foreach ($discovered as $item) {
            $results[] = $buildEntry(
                $item['id'],
                true,
                $originForOverride,
                $item['siteDir'],
                $item['configPath'],
                $item['dataDir'],
                null
            );
        }
        return $results;
    }

    // 拡張形式（sites 配列）
    if (isset($serverConfig['sites'])) {
        if (!is_array($serverConfig['sites'])) {
            throw new RuntimeException('Expected an array for sites in mghserver.json');
        }
        $results = [];
        $defaultHosts = [];
        foreach ($serverConfig['sites'] as $idx => $entry) {
            if (!is_array($entry) || empty($entry['siteDir']) || !is_string($entry['siteDir'])) {
                throw new RuntimeException("Invalid site entry at sites[$idx]: siteDir is required");
            }
            $enabled = array_key_exists('enabled', $entry) ? parseConfigBool('enabled', $entry['enabled']) : true;
            $isDefault = array_key_exists('default', $entry) ? parseConfigBool("sites[$idx].default", $entry['default']) : false;
            $entryOrigin = $effectiveOriginOverride
                ?? (isset($entry['origin']) && is_string($entry['origin']) && $entry['origin'] !== '' ? $entry['origin'] : $defaultOrigin);
            if ($isDefault) {
                $defaultHost = strtolower((string) (parse_url($entryOrigin, PHP_URL_HOST) ?? ''));
                if (isset($defaultHosts[$defaultHost])) {
                    throw new RuntimeException("Duplicate default site for host '$defaultHost' at sites[$idx]");
                }
                $defaultHosts[$defaultHost] = true;
            }
            $entrySiteDir = canonicalPath(absolutePath($dir, $entry['siteDir']));
            $entryConfigPath = canonicalPath("$entrySiteDir/conf/mghsite.json");
            $entryId = isset($entry['id']) && is_string($entry['id']) && $entry['id'] !== ''
                ? $entry['id']
                : basename($entrySiteDir);
            $entryDataDir = isset($entry['dataDir']) && is_string($entry['dataDir']) && $entry['dataDir'] !== ''
                ? canonicalPath(absolutePath($dir, $entry['dataDir']))
                : ($baseDataDir !== null ? canonicalPath("$baseDataDir/$entryId") : null);
            $endpointOverride = array_key_exists('endpoint', $entry) && $entry['endpoint'] !== null
                ? (string) $entry['endpoint']
                : null;

            $results[] = $buildEntry(
                $entryId,
                $enabled,
                $entryOrigin,
                $entrySiteDir,
                $entryConfigPath,
                $entryDataDir,
                $endpointOverride,
                $isDefault
            );
        }
        return $results;
    }

    // 基本形式（server.siteDir：単一サイトまたは親フォルダ自動検出）
    if (!empty($serverSection['siteDir']) && is_string($serverSection['siteDir'])) {
        $resolvedSiteDir = canonicalPath(absolutePath($dir, $serverSection['siteDir']));
        $discovered = discoverSitesFromDir($resolvedSiteDir, $baseDataDir);
        $results = [];
        foreach ($discovered as $item) {
            $results[] = $buildEntry(
                $item['id'],
                true,
                $defaultOrigin,
                $item['siteDir'],
                $item['configPath'],
                $item['dataDir'],
                null
            );
        }
        return $results;
    }

    return [];
}

/**
 * mghserver.json から、リクエストの Host と URL パスに一致するサイト定義を選択する。
 *
 * @return array{
 *     status: 'matched'|'host_mismatch'|'not_found'|'disabled',
 *     entry: ?array,
 *     siteDir: ?string,
 *     serverDir: string,
 *     multiSite: bool
 * }
 */
function selectServerSite(
    array $serverConfig,
    string $serverConfigDir,
    string $httpHost,
    string $requestPath,
    ?string $overrideSiteDir = null,
    ?string $overrideOrigin = null
): array {
    $dir = rtrim(str_replace('\\', '/', $serverConfigDir), '/');
    $sites = resolveServerSites($serverConfig, $dir, $overrideSiteDir, $overrideOrigin);
    if (!$sites) {
        return ['status' => 'not_found', 'entry' => null, 'siteDir' => null, 'serverDir' => $dir, 'multiSite' => false];
    }

    $reqHost = preg_replace('~:\d+$~', '', strtolower(trim($httpHost))) ?? '';
    $hostMatches = [];
    $best = null;
    $bestPrefixLen = -1;

    foreach ($sites as $idx => $entry) {
        if ($entry['webRoot'] === '') {
            throw new RuntimeException("Invalid site entry at index $idx: origin is required to build webRoot");
        }
        $base = parse_url($entry['webRoot']);
        if (!$base || !in_array(strtolower($base['scheme'] ?? ''), ['http', 'https'], true) || empty($base['host'])) {
            throw new RuntimeException("Invalid webRoot for site '{$entry['id']}': must be an HTTP(S) URL with a host");
        }
        if (strtolower($base['host']) !== $reqHost) {
            continue;
        }
        $hostMatches[] = $entry;
        $prefix = rtrim(rawurldecode($base['path'] ?? ''), '/');
        $matched = $prefix === ''
            || $requestPath === $prefix
            || str_starts_with($requestPath, $prefix . '/');
        if ($matched && strlen($prefix) > $bestPrefixLen) {
            $best = $entry;
            $bestPrefixLen = strlen($prefix);
        }
    }

    $multiSite = count($sites) > 1;
    if (!$hostMatches) {
        return ['status' => 'host_mismatch', 'entry' => null, 'siteDir' => null, 'serverDir' => $dir, 'multiSite' => $multiSite];
    }

    // ルート / および /favicon.ico へのアクセス時、既定サイト（default: true）があれば優先し、
    // なければ同一ホストに 1 サイトのみ登録されている場合の互換フォールバックを適用する。
    if ($best === null && in_array($requestPath, ['/', '/favicon.ico'], true)) {
        foreach ($hostMatches as $candidate) {
            if (!empty($candidate['default'])) {
                $best = $candidate;
                break;
            }
        }
        if ($best === null && count($hostMatches) === 1) {
            $best = $hostMatches[0];
        }
    }

    if ($best === null) {
        return ['status' => 'not_found', 'entry' => null, 'siteDir' => null, 'serverDir' => $dir, 'multiSite' => $multiSite];
    }

    if (!$best['enabled']) {
        return ['status' => 'disabled', 'entry' => $best, 'siteDir' => $best['siteDir'], 'serverDir' => $dir, 'multiSite' => $multiSite];
    }

    return [
        'status' => 'matched',
        'entry' => $best,
        'siteDir' => $best['siteDir'],
        'serverDir' => $dir,
        'multiSite' => $multiSite,
    ];
}

/**
 * サイト固有設定ファイル（conf/mghsite.json）のパスを解決する。
 */
function resolveSiteConfigPath(?string $siteDir = null, ?string $mghRoot = null): string
{
    $root = rtrim(str_replace('\\', '/', $mghRoot ?: dirname(__DIR__)), '/');

    $pickFromDir = static function (string $dir): string {
        $canon = canonicalPath($dir);
        $direct = "$canon/conf/mghsite.json";
        if (is_file($direct)) {
            return canonicalPath($direct);
        }
        $discovered = discoverSitesFromDir($canon);
        if ($discovered) {
            return $discovered[0]['configPath'];
        }
        return canonicalPath($direct);
    };

    if ($siteDir !== null && $siteDir !== '') {
        return $pickFromDir($siteDir);
    }

    $envSiteConfig = getenv('MGH_SITE_CONFIG');
    if ($envSiteConfig !== false && $envSiteConfig !== '') {
        return canonicalPath($envSiteConfig);
    }

    $envSiteDir = getenv('MGH_SITE_DIR');
    if ($envSiteDir !== false && $envSiteDir !== '') {
        return $pickFromDir($envSiteDir);
    }

    $discovered = discoverSitesFromDir("$root/sites");
    if ($discovered) {
        return $discovered[0]['configPath'];
    }

    return canonicalPath("$root/sites/conf/mghsite.json");
}

/**
 * サーバー設定（mghserver.json）とサイト固有設定（mghsite.json）を読み込み、
 * 階層 JSON をコア内部設定配列へ正規化し、相対パス・プレースホルダー・管理テーブルを展開して返す。
 *
 * @param string|null $filename 明示する mghsite.json パス（省略時は MGH_CONFIG または $siteDir から探索）。
 * @param string|null $siteDir 対象サイトパッケージディレクトリ（単一サイトまたは親フォルダ）。
 * @param array|null $serverOverride selectServerSite() が返した解決済みサイトエントリ。
 * @param string|null $serverOverrideDir $serverOverride の相対パス基準ディレクトリ。
 * @param string|null $mghHome 運用ルートディレクトリ（conf/mghserver.json の探索基準）。
 * @param string|null $htmlOutputDir CLI 指定の静的 HTML 出力先（未指定時はカレントの ./html）。
 * @param string|null $cmdToolEncode CLI 指定の出力文字コード（未指定時は UTF-8）。
 * @return array{array, array} パスを解決した設定と、変数を展開した管理テーブル。
 * @throws RuntimeException 設定または管理テーブルを読み込めない場合、configVer が不一致の場合、または真偽値設定が不正な場合。
 * @throws \JsonException JSON の構文が不正な場合。
 */
function loadConfig(
    ?string $filename = null,
    ?string $siteDir = null,
    ?array $serverOverride = null,
    ?string $serverOverrideDir = null,
    ?string $mghHome = null,
    ?string $htmlOutputDir = null,
    ?string $cmdToolEncode = null
): array {
    $cwd = getcwd() ?: dirname(__DIR__);
    $serverConfigPath = resolveServerConfigPath(mghHome: $mghHome);

    $config = [
        'mghSystemVer' => MGH_SYSTEM_VER,
        'mghConfigVer' => MGH_CONFIG_VER,
        'upperLevelAccess' => false,
        'writeState' => true,
        'logFile' => '',
        'logFileMaxSize' => 1024000,
        'lockFilePath' => '$' . '{docRoot}/runtime/locks',
        'lockRetryCount' => 50,
        'lockWaitTime' => 0.2,
        'lockTimeOut' => 10.0,
        'origin' => '',
        'webRoot' => '',
        'endpoint' => '',
        'topPage' => '/index.html',
        'htmlOutputDir' => canonicalPath("$cwd/html"),
        'cmdToolEncode' => 'UTF-8',
    ];
    $keyDirs = [
        'htmlOutputDir' => canonicalPath($cwd),
    ];

    $mergeArray = static function (array $data, string $dir) use (&$config, &$keyDirs): void {
        foreach ($data as $key => $value) {
            $config[$key] = $value;
            $keyDirs[$key] = $dir;
        }
    };

    $serverLayerSiteDir = null;
    $endpointOverride = null;

    // Layer 1: サーバー層（selectServerSite の結果または conf/mghserver.json）
    if ($serverOverride !== null) {
        $overrideDir = $serverOverrideDir ?: dirname($serverConfigPath);
        if (isset($serverOverride['runtimeControl']) && is_array($serverOverride['runtimeControl'])) {
            $mergeArray($serverOverride['runtimeControl'], $overrideDir);
        } else {
            $mergeArray(flattenRuntimeControlConfig($serverOverride), $overrideDir);
        }
        if (isset($serverOverride['origin']) && is_string($serverOverride['origin'])) {
            $config['origin'] = rtrim(trim($serverOverride['origin']), '/');
            $keyDirs['origin'] = $overrideDir;
        }
        if (isset($serverOverride['webRoot']) && is_string($serverOverride['webRoot']) && $serverOverride['webRoot'] !== '') {
            $config['webRoot'] = rtrim(trim($serverOverride['webRoot']), '/');
            $keyDirs['webRoot'] = $overrideDir;
        }
        if (array_key_exists('endpointOverride', $serverOverride) && $serverOverride['endpointOverride'] !== null) {
            $endpointOverride = normalizeEndpoint((string) $serverOverride['endpointOverride']);
        }
        if (!empty($serverOverride['dataDir']) && is_string($serverOverride['dataDir'])) {
            $config['dataDir'] = $serverOverride['dataDir'];
            $keyDirs['dataDir'] = $overrideDir;
        }
        if (!empty($serverOverride['siteDir']) && is_string($serverOverride['siteDir'])) {
            $serverLayerSiteDir = canonicalPath(absolutePath($overrideDir, $serverOverride['siteDir']));
        }
    } elseif (is_file($serverConfigPath)) {
        $serverData = loadConfigJson($serverConfigPath);
        $serverDir = dirname($serverConfigPath);
        $mergeArray(flattenRuntimeControlConfig($serverData), $serverDir);

        $resolvedSites = resolveServerSites($serverData, $serverDir);
        $matchedServerEntry = null;
        if ($siteDir !== null && $siteDir !== '') {
            $targetSiteDir = canonicalPath(absolutePath($cwd, $siteDir));
            foreach ($resolvedSites as $entry) {
                if (pathsEqual($entry['siteDir'], $targetSiteDir)) {
                    $matchedServerEntry = $entry;
                    break;
                }
            }
        } elseif ($resolvedSites) {
            foreach ($resolvedSites as $entry) {
                $matchedServerEntry = $entry;
                if ($entry['enabled']) {
                    break;
                }
            }
        }

        if ($matchedServerEntry !== null) {
            $config['origin'] = $matchedServerEntry['origin'];
            $keyDirs['origin'] = $serverDir;
            if ($matchedServerEntry['endpointOverride'] !== null) {
                $endpointOverride = $matchedServerEntry['endpointOverride'];
            }
            if ($matchedServerEntry['dataDir'] !== null) {
                $config['dataDir'] = $matchedServerEntry['dataDir'];
                $keyDirs['dataDir'] = $serverDir;
            }
            $serverLayerSiteDir = $matchedServerEntry['siteDir'];
        } else {
            $serverSection = isset($serverData['server']) && is_array($serverData['server']) ? $serverData['server'] : [];
            if (!empty($serverSection['origin']) && is_string($serverSection['origin'])) {
                $config['origin'] = rtrim(trim($serverSection['origin']), '/');
                $keyDirs['origin'] = $serverDir;
            }
            if (!empty($serverSection['dataDir']) && is_string($serverSection['dataDir'])) {
                $config['dataDir'] = $serverSection['dataDir'];
                $keyDirs['dataDir'] = $serverDir;
            }
        }
    }

    // Layer 2: サイト固有設定（conf/mghsite.json）
    $explicit = $filename ?: (getenv('MGH_CONFIG') ?: null);
    if ($explicit !== null && $explicit !== '') {
        $siteConfigPath = canonicalPath($explicit);
    } else {
        $effectiveSiteDir = ($siteDir !== null && $siteDir !== '') ? $siteDir : $serverLayerSiteDir;
        $siteConfigPath = resolveSiteConfigPath($effectiveSiteDir);
    }
    $siteRaw = loadConfigJson($siteConfigPath);
    $siteConfigDir = dirname($siteConfigPath);
    $mergeArray(flattenSiteConfig($siteRaw, $siteConfigPath), $siteConfigDir);

    if ($endpointOverride !== null) {
        $config['endpoint'] = $endpointOverride;
    }

    // origin + endpoint から webRoot を合成する
    if ($config['origin'] !== '') {
        $config['webRoot'] = buildWebRoot($config['origin'], (string) ($config['endpoint'] ?? ''));
    }

    // topPage を webRoot と合成する
    if (isset($config['topPage']) && is_string($config['topPage']) && $config['topPage'] !== '') {
        $topRaw = $config['topPage'];
        if (str_contains($topRaw, '$' . '{webRoot}') || str_contains($topRaw, '$' . '{WEB_ROOT}')) {
            $config['topPage'] = str_replace(['$' . '{webRoot}', '$' . '{WEB_ROOT}'], (string) $config['webRoot'], $topRaw);
        } elseif (!preg_match('~^https?://~i', $topRaw) && $config['webRoot'] !== '') {
            $config['topPage'] = rtrim((string) $config['webRoot'], '/') . '/' . ltrim($topRaw, '/');
        }
    }

    // CLI 指定の出力先・文字コードで上書きする
    if ($htmlOutputDir !== null && $htmlOutputDir !== '') {
        $config['htmlOutputDir'] = $htmlOutputDir;
        $keyDirs['htmlOutputDir'] = canonicalPath($cwd);
    }
    if ($cmdToolEncode !== null && $cmdToolEncode !== '') {
        $config['cmdToolEncode'] = $cmdToolEncode;
    }

    foreach (BOOLEAN_CONFIG_KEYS as $key) {
        if (array_key_exists($key, $config)) {
            $config[$key] = parseConfigBool($key, $config[$key]);
        }
    }

    // 素材の配置が環境ごとに異なる場合は、MGH_DOC_ROOT で設定値を上書きできる。
    $root = getenv('MGH_DOC_ROOT');
    $docRootBase = $keyDirs['docRoot'] ?? $siteConfigDir;
    $config['docRoot'] = canonicalPath(absolutePath($docRootBase, $root === false ? ($config['docRoot'] ?? '..') : $root));

    // 永続データディレクトリ（dataDir）が指定された場合は絶対パスへ解決する。
    $envDataDir = getenv('MGH_DATA_DIR');
    $dataDir = '';
    if ($envDataDir !== false && $envDataDir !== '') {
        $dataDir = canonicalPath(str_replace(['$' . '{docRoot}', '$' . '{DOC_ROOT}'], $config['docRoot'], $envDataDir));
        $config['dataDir'] = $dataDir;
    } elseif (!empty($config['dataDir']) && is_string($config['dataDir'])) {
        $rawDataDir = str_replace(['$' . '{docRoot}', '$' . '{DOC_ROOT}'], $config['docRoot'], $config['dataDir']);
        $dataDirBase = $keyDirs['dataDir'] ?? $siteConfigDir;
        $dataDir = canonicalPath(absolutePath($dataDirBase, $rawDataDir));
        $config['dataDir'] = $dataDir;
    }

    // 公開素材と出力先のパス解決
    foreach (['webAssetRoot', 'htmlOutputDir'] as $key) {
        if (!empty($config[$key])) {
            $value = str_replace(['$' . '{docRoot}', '$' . '{DOC_ROOT}'], $config['docRoot'], (string) $config[$key]);
            $baseDir = $keyDirs[$key] ?? $siteConfigDir;
            $config[$key] = canonicalPath(absolutePath($baseDir, $value));
        }
    }

    // 状態・ログ・ロックファイルのパス解決（dataDir 指定時は ${dataDir} 展開およびサイト内 runtime/ からの自動リマップを行う）
    $docRootNorm = rtrim($config['docRoot'], '/');
    $dataDirNorm = rtrim($dataDir, '/');
    foreach (['accessCounter', 'lockFilePath', 'logFile',
        'accessLogFile', 'accessReportFile', 'bannerCounterFile'] as $key) {
        if (!empty($config[$key])) {
            $raw = (string) $config[$key];
            $usedDataPlaceholder = str_contains($raw, '$' . '{dataDir}') || str_contains($raw, '$' . '{DATA_DIR}');
            $value = str_replace(['$' . '{docRoot}', '$' . '{DOC_ROOT}'], $config['docRoot'], $raw);
            if ($dataDirNorm !== '') {
                $value = str_replace(['$' . '{dataDir}', '$' . '{DATA_DIR}'], $dataDirNorm, $value);
            }
            $baseDir = $keyDirs[$key] ?? $siteConfigDir;
            $resolved = canonicalPath(absolutePath($baseDir, $value));
            if ($dataDirNorm !== '' && !$usedDataPlaceholder) {
                $resolved = remapRuntimePathToDataDir($resolved, $docRootNorm, $dataDirNorm);
            }
            $config[$key] = $resolved;
        }
    }

    $tableBaseDir = $keyDirs['tableFile'] ?? $siteConfigDir;
    $tableFile = canonicalPath(absolutePath($tableBaseDir, (string) ($config['tableFile'] ?? 'mghtable.json')));
    $tables = loadJson($tableFile);
    validateTableOptions($tables, $tableFile);
    // 管理テーブルの配列をたどり、文字列のテンプレート変数を展開する（旧 ${TEMPLATE} も互換展開）。
    array_walk_recursive($tables, static function (&$value) use ($config): void {
        if (is_string($value)) {
            $value = str_replace(['$' . '{template}', '$' . '{TEMPLATE}'], (string) ($config['template'] ?? ''), $value);
        }
    });
    return [$config, $tables];
}

/**
 * dataDir 指定時に、サイトパッケージ内の runtime/{data,locks,log} を指す既定パスを
 * 永続データディレクトリ（dataDir）配下へ自動リマップする。
 */
function remapRuntimePathToDataDir(string $resolvedPath, string $docRoot, string $dataDir): string
{
    $mappings = [
        "$docRoot/runtime/data" => $dataDir,
        "$docRoot/runtime/locks" => "$dataDir/locks",
        "$docRoot/runtime/log" => "$dataDir/log",
    ];
    foreach ($mappings as $sourceBase => $targetBase) {
        if (pathsEqual($resolvedPath, $sourceBase)) {
            return canonicalPath($targetBase);
        }
        $prefix = $sourceBase . '/';
        if (pathsEqual(substr($resolvedPath, 0, strlen($prefix)), $prefix)) {
            return canonicalPath($targetBase . '/' . substr($resolvedPath, strlen($prefix)));
        }
    }
    return $resolvedPath;
}

/**
 * 管理テーブル（mghtable.json）の groups / contents に含まれる option を厳密検証する。
 * 旧整数ビット値は廃止し、true/false を持つオブジェクトのみ許可する。
 */
function validateTableOptions(array $tables, string $tableFile): void
{
    $groupKeys = ['menuDropdown', 'menuBarPages', 'groupMenuPages'];
    foreach (($tables['groups'] ?? []) as $i => $row) {
        if (!is_array($row)) {
            continue;
        }
        if (array_key_exists('option', $row) && $row['option'] !== null) {
            $opt = $row['option'];
            if (!is_array($opt) || ($opt !== [] && array_is_list($opt))) {
                throw new RuntimeException("Expected object (boolean flags) for groups[$i].option in $tableFile");
            }
            foreach ($groupKeys as $k) {
                if (array_key_exists($k, $opt) && !is_bool($opt[$k])) {
                    throw new RuntimeException("Expected boolean (true/false) for groups[$i].option.$k in $tableFile");
                }
            }
        }
        if (array_key_exists('contents', $row) && $row['contents'] !== null) {
            $gContents = $row['contents'];
            if (!is_array($gContents) || $gContents === [] || array_is_list($gContents)) {
                throw new RuntimeException("Expected non-empty object (contentid map) for groups[$i].contents in $tableFile");
            }
            foreach ($gContents as $cid => $entry) {
                if (!is_string($cid) || trim($cid) === '') {
                    throw new RuntimeException("Expected non-empty string contentid key in groups[$i].contents in $tableFile");
                }
                if (!is_array($entry) || ($entry !== [] && array_is_list($entry))) {
                    throw new RuntimeException("Expected object for groups[$i].contents.$cid in $tableFile");
                }
                if (array_key_exists('option', $entry) && $entry['option'] !== null) {
                    $cOpt = $entry['option'];
                    if (!is_array($cOpt) || ($cOpt !== [] && array_is_list($cOpt))) {
                        throw new RuntimeException("Expected object (boolean flags) for groups[$i].contents.$cid.option in $tableFile");
                    }
                    foreach ($groupKeys as $k) {
                        if (array_key_exists($k, $cOpt) && !is_bool($cOpt[$k])) {
                            throw new RuntimeException("Expected boolean (true/false) for groups[$i].contents.$cid.option.$k in $tableFile");
                        }
                    }
                }
            }
        }
    }

    $contentKeys = ['hideInMenu'];
    if (!isset($tables['pages']) && isset($tables['contents'])) {
        throw new RuntimeException("Legacy 'contents' array format is no longer supported; migrate to 'pages' with 'contents' map in $tableFile");
    }
    foreach (($tables['pages'] ?? []) as $i => $row) {
        if (!is_array($row)) {
            throw new RuntimeException("Expected object for pages[$i] in $tableFile");
        }
        if (array_key_exists('option', $row) && $row['option'] !== null) {
            $opt = $row['option'];
            if (!is_array($opt) || ($opt !== [] && array_is_list($opt))) {
                throw new RuntimeException("Expected object (boolean flags) for pages[$i].option in $tableFile");
            }
            foreach ($contentKeys as $k) {
                if (array_key_exists($k, $opt) && !is_bool($opt[$k])) {
                    throw new RuntimeException("Expected boolean (true/false) for pages[$i].option.$k in $tableFile");
                }
            }
        }
        if (array_key_exists('contents', $row)) {
            $contentsMap = $row['contents'];
            if (!is_array($contentsMap) || ($contentsMap !== [] && array_is_list($contentsMap))) {
                throw new RuntimeException("Expected object (contentid map) for pages[$i].contents in $tableFile");
            }
            foreach ($contentsMap as $cid => $cEntry) {
                if (!is_array($cEntry)) {
                    throw new RuntimeException("Expected object for pages[$i].contents.$cid in $tableFile");
                }
                if (array_key_exists('default', $cEntry) && !is_bool($cEntry['default'])) {
                    throw new RuntimeException("Expected boolean (true/false) for pages[$i].contents.$cid.default in $tableFile");
                }
                if (array_key_exists('option', $cEntry) && $cEntry['option'] !== null) {
                    $cOpt = $cEntry['option'];
                    if (!is_array($cOpt) || ($cOpt !== [] && array_is_list($cOpt))) {
                        throw new RuntimeException("Expected object (boolean flags) for pages[$i].contents.$cid.option in $tableFile");
                    }
                    foreach ($contentKeys as $k) {
                        if (array_key_exists($k, $cOpt) && !is_bool($cOpt[$k])) {
                            throw new RuntimeException("Expected boolean (true/false) for pages[$i].contents.$cid.option.$k in $tableFile");
                        }
                    }
                }
            }
        }
    }
}

/**
 * 真偽値の設定項目を bool に正規化する。既存設定との互換のため 0 / 1 も受け付ける。
 */
function parseConfigBool(string $key, mixed $value): bool
{
    if (is_bool($value)) {
        return $value;
    }
    if ($value === 0 || $value === 1) {
        return $value === 1;
    }
    throw new RuntimeException("Expected boolean (true/false) for $key");
}

/**
 * UTF-8 の JSON を読み込み、設定や管理テーブルを連想配列に変換する。
 */
function loadJson(string $path): array
{
    $data = json_decode(readUtf8($path), true, flags: JSON_THROW_ON_ERROR);
    if (!is_array($data)) {
        throw new RuntimeException("Expected a JSON object: $path");
    }
    return $data;
}
