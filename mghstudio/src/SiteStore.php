<?php

declare(strict_types=1);

namespace MergeHtml\Studio;

use InvalidArgumentException;
use JsonException;
use MergeHtml\Core\MergeContext;
use RuntimeException;
use function MergeHtml\Core\{absolutePath, assertConfigVersion, canonicalPath, defaultLogoSvgPath, flattenRuntimeControlConfig, injectDefaultFavicon, isLegacyConfigVersion, isSupportedConfigVersion, loadConfig, loadConfigJson, loadJson, normalizePath, pathsEqual, pathWithin, readUtf8, renderSearchPage as coreRenderSearchPage};
use const MergeHtml\Core\MGH_CONFIG_VER;

/**
 * サイトパッケージ（conf / contents / template）の読み込み・検証・編集・プレビュー描画を担う。
 * 既存の mghcore（通常プレビューは writeState: true、raw=1・検索時は writeState: false）を再利用し、公開サーバーには一切影響を与えない。
 */
final class SiteStore
{
    public readonly string $siteDir;
    public readonly string $configPath;
    public readonly string $mghRoot;

    /** プレビューで許可する静的素材拡張子と MIME タイプ */
    private const PREVIEW_ASSET_TYPES = [
        'avif' => 'image/avif',
        'bmp' => 'image/bmp',
        'css' => 'text/css; charset=utf-8',
        'gif' => 'image/gif',
        'htm' => 'text/html; charset=utf-8',
        'html' => 'text/html; charset=utf-8',
        'ico' => 'image/vnd.microsoft.icon',
        'jpeg' => 'image/jpeg',
        'jpg' => 'image/jpeg',
        'js' => 'text/javascript; charset=utf-8',
        'json' => 'application/json; charset=utf-8',
        'mp4' => 'video/mp4',
        'pdf' => 'application/pdf',
        'png' => 'image/png',
        'svg' => 'image/svg+xml',
        'txt' => 'text/plain; charset=utf-8',
        'webm' => 'video/webm',
        'webp' => 'image/webp',
        'wmv' => 'video/x-ms-wmv',
        'woff' => 'font/woff',
        'woff2' => 'font/woff2',
        'zip' => 'application/zip',
    ];

    /** Windows 予約ファイル名 */
    private const WINDOWS_RESERVED = [
        'CON', 'PRN', 'AUX', 'NUL',
        'COM1', 'COM2', 'COM3', 'COM4', 'COM5', 'COM6', 'COM7', 'COM8', 'COM9',
        'LPT1', 'LPT2', 'LPT3', 'LPT4', 'LPT5', 'LPT6', 'LPT7', 'LPT8', 'LPT9',
    ];

    public function __construct(string $siteDir, string $mghRoot)
    {
        $resolvedRoot = realpath($mghRoot);
        if ($resolvedRoot === false || !is_file($resolvedRoot . '/mghcore/bootstrap.php')) {
            throw new RuntimeException("mghcore/bootstrap.php が見つかりません: $mghRoot");
        }
        $this->mghRoot = rtrim(str_replace('\\', '/', $resolvedRoot), '/');
        require_once $this->mghRoot . '/mghcore/bootstrap.php';

        $resolvedSite = realpath($siteDir);
        if ($resolvedSite === false || !is_dir($resolvedSite)) {
            throw new RuntimeException("サイトディレクトリが見つかりません: $siteDir");
        }
        $this->siteDir = rtrim(str_replace('\\', '/', $resolvedSite), '/');

        $candidate = is_file($this->siteDir . '/conf/mghsite.json')
            ? $this->siteDir . '/conf/mghsite.json'
            : $this->siteDir . '/conf/mghconfig.json';
        if (!is_file($candidate)) {
            throw new RuntimeException("サイト設定ファイルが見つかりません: {$this->siteDir}/conf/mghsite.json");
        }
        $this->configPath = canonicalPath($candidate);
    }

    /**
     * mghstudio/conf/mghstudio.json の階層設定を読み込む（未配置時は既定値を返す）。
     * 存在する場合はサポート対象バージョン（2.1.0 / 互換 2.0.0）を検証する。
     */
    public static function loadStudioConfig(?string $path = null): array
    {
        $expectedVer = defined('MergeHtml\\Core\\MGH_CONFIG_VER') ? MGH_CONFIG_VER : '2.1.0';
        $defaults = [
            'configVer' => $expectedVer,
            'server' => [
                'host' => '127.0.0.1',
                'port' => 5173,
                'autoPort' => true,
                'openBrowser' => false,
            ],
            'watch' => [
                'intervalMs' => 250,
                'debounceMs' => 200,
            ],
            'workspace' => [
                'sitesDir' => '../../sites',
                'upperLevelAccess' => false,
            ],
            'log' => [
                'file' => '',
                'maxSize' => 1024000,
            ],
            'lock' => [
                'dir' => '${docRoot}/runtime/locks',
                'retryCount' => 50,
                'waitTime' => 0.2,
                'timeOut' => 10,
            ],
        ];
        $file = $path ?: (dirname(__DIR__) . '/conf/mghstudio.json');
        if (!is_file($file)) {
            return $defaults;
        }
        $raw = @file_get_contents($file);
        if ($raw === false) {
            throw new RuntimeException("mghstudio.json を読み込めません: $file");
        }
        $parsed = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($parsed)) {
            throw new RuntimeException("Expected a JSON object: $file");
        }
        $gotVer = $parsed['configVer'] ?? null;
        $verOk = is_string($gotVer) && (
            function_exists('MergeHtml\\Core\\isSupportedConfigVersion')
                ? isSupportedConfigVersion($gotVer)
                : in_array($gotVer, ['2.0.0', '2.1.0'], true)
        );
        if (!$verOk) {
            $got = is_string($gotVer) && $gotVer !== '' ? $gotVer : '(missing)';
            throw new RuntimeException("Unsupported configVer in $file: expected $expectedVer, got $got");
        }

        $merged = $defaults;
        $merged['configVer'] = $gotVer;
        foreach (['server', 'watch', 'workspace', 'log', 'lock'] as $section) {
            if (isset($parsed[$section]) && is_array($parsed[$section])) {
                $merged[$section] = array_replace($defaults[$section], $parsed[$section]);
            }
        }
        return $merged;
    }

    /**
     * mghstudio.json の workspace.sitesDir を絶対パスに解決して返す。
     */
    public static function resolveStudioSitesDir(?array $studioConfig = null, ?string $studioConfigPath = null): ?string
    {
        $file = $studioConfigPath ?: (dirname(__DIR__) . '/conf/mghstudio.json');
        $cfg = $studioConfig ?? self::loadStudioConfig($file);
        $rawDir = trim((string) ($cfg['workspace']['sitesDir'] ?? ''));
        if ($rawDir === '') {
            return null;
        }
        $baseDir = dirname($file);
        $resolved = preg_match('~^(?:/|[a-zA-Z]:[/\\\\])~', $rawDir)
            ? $rawDir
            : ($baseDir . '/' . $rawDir);
        $real = realpath($resolved);
        return rtrim(str_replace('\\', '/', $real !== false ? $real : $resolved), '/');
    }

    /**
     * 2 種類の設定ファイルパス（site / studio）を返す。
     *
     * @return array{site: string, studio: string}
     */
    public function configScopeFiles(): array
    {
        return [
            'site' => $this->configPath,
            'studio' => canonicalPath(dirname(__DIR__) . '/conf/mghstudio.json'),
        ];
    }

    /**
     * mghsite.json の生データと解決済みデータ、テーブルファイルの絶対パスを返す。
     * mghstudio.json の実行制御設定（workspace / log / lock）のみを重ね、conf/mghserver.json には依存しない。
     *
     * @return array{rawConfig: array, resolvedConfig: array, rawTable: array, resolvedTable: array, tablePath: string}
     */
    public function loadAll(): array
    {
        $rawConfig = loadConfigJson($this->configPath);
        $studioPath = canonicalPath(dirname(__DIR__) . '/conf/mghstudio.json');
        $studioConfig = self::loadStudioConfig($studioPath);
        $studioOverride = [
            'runtimeControl' => flattenRuntimeControlConfig($studioConfig),
        ];
        [$resolvedConfig, $resolvedTable] = loadConfig(
            $this->configPath,
            serverOverride: $studioOverride,
            serverOverrideDir: dirname($studioPath)
        );
        $tableFile = (string) ($rawConfig['site']['tableFile'] ?? 'mghtable.json');
        $tablePath = canonicalPath(absolutePath(dirname($this->configPath), $tableFile));
        $rawTable = loadJson($tablePath);
        return [
            'rawConfig' => $rawConfig,
            'resolvedConfig' => $resolvedConfig,
            'rawTable' => $rawTable,
            'resolvedTable' => $resolvedTable,
            'tablePath' => $tablePath,
        ];
    }

    /**
     * GUI 初期表示・更新用のサイト全体サマリーを返す。
     */
    public function getSiteSummary(): array
    {
        $all = $this->loadAll();
        $rawConfig = $all['rawConfig'];
        $resolvedConfig = $all['resolvedConfig'];
        $rawTable = $all['rawTable'];
        $resolvedTable = $all['resolvedTable'];

        $check = $this->runCheck(['g', 'c', 'r'], $resolvedConfig, $resolvedTable);
        $templateVal = (string) ($rawConfig['site']['template'] ?? '');
        $docRoot = (string) $resolvedConfig['docRoot'];

        $contentsAnnotated = [];
        foreach (($rawTable['pages'] ?? []) as $idx => $row) {
            $resolvedRow = $resolvedTable['pages'][$idx] ?? $row;
            $contentsAnnotated[] = $this->annotateContentRow($row, $resolvedRow, $docRoot, $templateVal);
        }

        $rawConfigVer = (string) ($rawConfig['configVer'] ?? MGH_CONFIG_VER);
        $siteNeedsUpgrade = isLegacyConfigVersion($rawConfigVer);
        $studioCfg = self::loadStudioConfig($this->configScopeFiles()['studio']);
        $studioConfigVer = (string) ($studioCfg['configVer'] ?? MGH_CONFIG_VER);
        $studioNeedsUpgrade = is_file($this->configScopeFiles()['studio']) && isLegacyConfigVersion($studioConfigVer);
        $legacyScopes = [];
        if ($siteNeedsUpgrade) {
            $legacyScopes[] = [
                'scope' => 'site',
                'label' => 'mghsite.json',
                'configVer' => $rawConfigVer,
                'path' => $this->configPath,
            ];
        }
        if ($studioNeedsUpgrade) {
            $legacyScopes[] = [
                'scope' => 'studio',
                'label' => 'mghstudio.json',
                'configVer' => $studioConfigVer,
                'path' => $this->configScopeFiles()['studio'],
            ];
        }

        return [
            'siteName' => basename($this->siteDir),
            'siteDir' => $this->siteDir,
            'configPath' => $this->configPath,
            'tablePath' => $all['tablePath'],
            'docRoot' => $docRoot,
            'defaultTitle' => (string) ($rawConfig['site']['defaultTitle'] ?? ''),
            'templateDir' => $templateVal,
            'tableVersion' => (string) ($rawTable['version'] ?? ''),
            'groups' => $rawTable['groups'] ?? [],
            'contents' => $contentsAnnotated,
            'check' => $check,
            'configStatus' => [
                'configVer' => $rawConfigVer,
                'latestConfigVer' => MGH_CONFIG_VER,
                'needsUpgrade' => $legacyScopes !== [],
                'legacyScopes' => $legacyScopes,
            ],
            'responsive' => [
                'enabled' => (bool) ($resolvedConfig['responsiveEnabled'] ?? true),
                'tabletMaxWidth' => (int) ($resolvedConfig['tabletMaxWidth'] ?? 1024),
                'mobileMaxWidth' => (int) ($resolvedConfig['mobileMaxWidth'] ?? 767),
            ],
        ];
    }

    /**
     * コンテンツレコードに、参照ファイル（テンプレート・コンテント・バナー）の分類と存在情報を付加する。
     */
    private function annotateContentRow(array $rawRow, array $resolvedRow, string $docRoot, string $templateVal): array
    {
        $refs = [
            'template' => null,
            'templates' => [],
            'contents' => [],
            'imports' => [],
            'banners' => [],
        ];
        $seenImports = [];
        $seenBanners = [];

        $extractEmbeddedRefs = function (string $htmlFile, bool $fromTemplate) use ($docRoot, &$refs, &$seenImports, &$seenBanners): void {
            $htmlText = @file_get_contents($htmlFile);
            if ($htmlText === false || $htmlText === '') {
                return;
            }
            if (preg_match_all('~<!--\s*mgh:(IMPORT|BANNER)\b(.*?)-->~i', $htmlText, $matches, PREG_SET_ORDER)) {
                foreach ($matches as $m) {
                    $tagKind = strtoupper($m[1]);
                    $opts = \MergeHtml\Core\tagOptions($m[2]);
                    if ($tagKind === 'IMPORT') {
                        $impType = strtolower(trim((string) ($opts['type'] ?? '')));
                        $cleaned = ($impType === 'body' || $impType === 'title')
                            ? trim((string) ($opts['src'] ?? ''))
                            : '';
                        if ($cleaned === '') {
                            continue;
                        }
                        $resolvedRel = $this->toDocRelativePath($docRoot, $cleaned);
                        if (isset($seenImports[$resolvedRel])) {
                            continue;
                        }
                        $seenImports[$resolvedRel] = true;
                        $iFull = $this->safeDocRootPath($docRoot, $cleaned);
                        $refs['imports'][] = [
                            'key' => 'IMPORT',
                            'raw' => $cleaned,
                            'resolved' => $resolvedRel,
                            'exists' => $iFull !== null && is_file($iFull),
                            'fromTemplate' => $fromTemplate,
                        ];
                    } else {
                        $cleaned = trim((string) ($opts['src'] ?? ($opts['file'] ?? '')));
                        if ($cleaned === '') {
                            continue;
                        }
                        $resolvedRel = $this->toDocRelativePath($docRoot, $cleaned);
                        if (isset($seenBanners[$resolvedRel])) {
                            continue;
                        }
                        $seenBanners[$resolvedRel] = true;
                        $bFull = $this->safeDocRootPath($docRoot, $cleaned);
                        $refs['banners'][] = [
                            'key' => 'BANNER',
                            'raw' => $cleaned,
                            'resolved' => $resolvedRel,
                            'exists' => $bFull !== null && is_file($bFull),
                            'fromTemplate' => $fromTemplate,
                        ];
                    }
                }
            }
        };

        $templateResolved = '';
        foreach (['template', 'templateTablet', 'templateMobile'] as $tplKey) {
            $tplRaw = trim((string) ($rawRow[$tplKey] ?? ''));
            if ($tplRaw === '') {
                continue;
            }
            $tplRes = (string) ($resolvedRow[$tplKey] ?? str_replace(['$' . '{template}', '$' . '{TEMPLATE}'], $templateVal, $tplRaw));
            if ($tplKey === 'template') {
                $templateResolved = $tplRes;
            }
            $full = $this->safeDocRootPath($docRoot, $tplRes);
            $exists = $full !== null && is_file($full);
            $tplRef = [
                'key' => $tplKey,
                'raw' => $tplRaw,
                'resolved' => $this->toDocRelativePath($docRoot, $tplRes),
                'exists' => $exists,
            ];
            if ($tplKey === 'template') {
                $refs['template'] = $tplRef;
            }
            $refs['templates'][] = $tplRef;
            // テンプレート内の mgh:IMPORT / mgh:BANNER タグ参照を補助抽出
            if ($exists && $full !== null) {
                $extractEmbeddedRefs($full, true);
            }
        }

        $knownMeta = ['caption', 'default', 'lastupd', 'option', 'width'];
        $rawContentsMap = isset($rawRow['contents']) && is_array($rawRow['contents']) ? $rawRow['contents'] : [];
        $resContentsMap = isset($resolvedRow['contents']) && is_array($resolvedRow['contents']) ? $resolvedRow['contents'] : [];
        foreach ($rawContentsMap as $cid => $cEntry) {
            if (!is_array($cEntry)) {
                continue;
            }
            $resEntry = isset($resContentsMap[$cid]) && is_array($resContentsMap[$cid]) ? $resContentsMap[$cid] : $cEntry;
            foreach ($cEntry as $key => $val) {
                if (in_array($key, $knownMeta, true) || !is_string($val)) {
                    continue;
                }
                $resolvedVal = (string) ($resEntry[$key] ?? $val);
                $isBannerKey = (bool) preg_match('~^banner\d*$~i', (string) $key);
                $isContentKey = (bool) preg_match('~^content\d*$~i', (string) $key);
                $looksHtml = (bool) preg_match('~\.html?$~i', $resolvedVal);
                if ($key === 'template') {
                    if (trim($val) !== '') {
                        $full = $this->safeDocRootPath($docRoot, $resolvedVal);
                        $exists = $full !== null && is_file($full);
                        if ($exists && $full !== null) {
                            $extractEmbeddedRefs($full, true);
                        }
                    }
                    continue;
                }
                if ($isBannerKey) {
                    $full = $this->safeDocRootPath($docRoot, $resolvedVal);
                    $resolvedRel = $this->toDocRelativePath($docRoot, $resolvedVal);
                    $seenBanners[$resolvedRel] = true;
                    $refs['banners'][] = [
                        'key' => "$cid.$key",
                        'contentid' => (string) $cid,
                        'raw' => $val,
                        'resolved' => $resolvedRel,
                        'exists' => $full !== null && is_file($full),
                        'fromTemplate' => false,
                    ];
                } elseif ($isContentKey || $looksHtml) {
                    $full = $this->safeDocRootPath($docRoot, $resolvedVal);
                    $exists = $full !== null && is_file($full);
                    $refs['contents'][] = [
                        'key' => "$cid.$key",
                        'contentid' => (string) $cid,
                        'raw' => $val,
                        'resolved' => $this->toDocRelativePath($docRoot, $resolvedVal),
                        'exists' => $exists,
                    ];
                    if ($exists && $full !== null) {
                        $extractEmbeddedRefs($full, false);
                    }
                }
            }
        }

        $defaultCid = \MergeHtml\Core\defaultContentId($rawRow) ?? '';
        $defaultCaption = ($defaultCid !== '' && isset($rawContentsMap[$defaultCid]['caption']))
            ? (string) $rawContentsMap[$defaultCid]['caption']
            : '';

        return [
            'raw' => $rawRow,
            'resolvedTemplate' => $templateResolved,
            'defaultContentId' => $defaultCid,
            'contentIds' => array_map('strval', array_keys($rawContentsMap)),
            'caption' => $defaultCaption,
            'refs' => $refs,
        ];
    }

    /**
     * 2 種類の分離設定ファイル（site / studio）の表示・編集用データを返す。
     */
    public function getConfigData(string $activeScope = 'site'): array
    {
        $all = $this->loadAll();
        $resolved = $all['resolvedConfig'];
        $scopeFiles = $this->configScopeFiles();
        $scopeMeta = [
            'site' => ['label' => 'サイト固有 (mghsite.json)', 'desc' => '対象サイトパッケージ固有のエンドポイント・タイトル・テンプレート・パス変換・カウンタ・ランキング設定'],
            'studio' => ['label' => 'mghstudio (mghstudio.json)', 'desc' => 'ローカル GUI サーバーの待受ポート・監視間隔・参照サイトディレクトリ・ログ・排他ロック設定'],
        ];
        if (!isset($scopeMeta[$activeScope])) {
            $activeScope = 'site';
        }

        $allSchemas = self::configSchemaByScope();
        $scopes = [];
        foreach ($scopeMeta as $scope => $meta) {
            $filePath = $scopeFiles[$scope];
            $exists = is_file($filePath);
            if ($scope === 'studio') {
                $raw = self::loadStudioConfig($filePath);
            } else {
                $raw = $exists ? loadConfigJson($filePath) : [];
            }
            $schema = $allSchemas[$scope];
            $pathChecks = $this->buildPathChecks($scope, $filePath, $raw, $resolved, $all['tablePath']);
            $ver = (string) ($raw['configVer'] ?? MGH_CONFIG_VER);
            $scopes[$scope] = [
                'scope' => $scope,
                'label' => $meta['label'],
                'desc' => $meta['desc'],
                'configPath' => $filePath,
                'exists' => $exists,
                'configVer' => $ver,
                'latestConfigVer' => MGH_CONFIG_VER,
                'isLegacy' => $exists && isLegacyConfigVersion($ver),
                'raw' => $raw,
                'pathChecks' => $pathChecks,
                'schema' => $schema,
            ];
        }

        $current = $scopes[$activeScope];
        return [
            'scope' => $activeScope,
            'configPath' => $current['configPath'],
            'raw' => $current['raw'],
            'resolved' => $resolved,
            'pathChecks' => $current['pathChecks'],
            'schema' => $current['schema'],
            'scopes' => $scopes,
        ];
    }

    /**
     * ドット記法キー（例: 'site.docRoot'）で階層配列から値を取得する。
     */
    private static function getNestedValue(array $data, string $dotKey, bool &$found = false): mixed
    {
        $found = false;
        if (!str_contains($dotKey, '.')) {
            if (array_key_exists($dotKey, $data)) {
                $found = true;
                return $data[$dotKey];
            }
            return null;
        }
        $cur = $data;
        foreach (explode('.', $dotKey) as $seg) {
            if (!is_array($cur) || !array_key_exists($seg, $cur)) {
                return null;
            }
            $cur = $cur[$seg];
        }
        $found = true;
        return $cur;
    }

    /**
     * ドット記法キー（例: 'site.docRoot'）で階層配列へ値を設定する。
     */
    private static function setNestedValue(array &$data, string $dotKey, mixed $value): void
    {
        if (!str_contains($dotKey, '.')) {
            $data[$dotKey] = $value;
            return;
        }
        $segments = explode('.', $dotKey);
        $cur = &$data;
        $last = array_pop($segments);
        foreach ($segments as $seg) {
            if (!isset($cur[$seg]) || !is_array($cur[$seg])) {
                $cur[$seg] = [];
            }
            $cur = &$cur[$seg];
        }
        $cur[$last] = $value;
    }

    private function buildPathChecks(string $scope, string $filePath, array $raw, array $resolved, string $tablePath): array
    {
        $pathChecks = [];
        $dir = dirname($filePath);
        $pathKeysByScope = [
            'site' => [
                'site.docRoot' => 'docRoot',
                'site.webAssetRoot' => 'webAssetRoot',
                'site.template' => 'template',
                'site.tableFile' => 'tableFile',
                'counter.file' => 'accessCounter',
                'banner.counterFile' => 'bannerCounterFile',
                'accessReport.logFile' => 'accessLogFile',
                'accessReport.reportFile' => 'accessReportFile',
            ],
            'studio' => [
                'workspace.sitesDir' => null,
                'log.file' => 'logFile',
                'lock.dir' => 'lockFilePath',
            ],
        ];
        foreach ($pathKeysByScope[$scope] ?? [] as $dotKey => $resolvedKey) {
            $rawVal = (string) (self::getNestedValue($raw, $dotKey) ?? '');
            if ($dotKey === 'site.template') {
                $resPath = canonicalPath(absolutePath($resolved['docRoot'], $rawVal));
                $exists = is_dir($resPath);
            } elseif ($dotKey === 'site.tableFile') {
                $resPath = $tablePath;
                $exists = is_file($resPath);
            } elseif ($dotKey === 'workspace.sitesDir') {
                $resPath = $rawVal !== '' ? canonicalPath(absolutePath($dir, $rawVal)) : '';
                $exists = $resPath !== '' && is_dir($resPath);
            } elseif ($dotKey === 'accessReport.logFile' || $dotKey === 'log.file') {
                $resPath = $resolvedKey !== null ? (string) ($resolved[$resolvedKey] ?? '') : '';
                $exists = $resPath !== '' && is_dir(dirname($resPath));
            } elseif ($dotKey === 'lock.dir') {
                $resPath = $resolvedKey !== null ? (string) ($resolved[$resolvedKey] ?? '') : '';
                $exists = $resPath !== '' && (is_dir($resPath) || is_dir(dirname($resPath)));
            } else {
                $resPath = $resolvedKey !== null ? (string) ($resolved[$resolvedKey] ?? '') : '';
                if ($resPath === '' && $dotKey === 'site.webAssetRoot') {
                    $resPath = (string) ($resolved['docRoot'] ?? '');
                }
                $exists = $resPath !== '' && (is_file($resPath) || is_dir($resPath));
            }
            $pathChecks[$dotKey] = [
                'raw' => $rawVal,
                'resolved' => $resPath,
                'exists' => $exists,
                'configDir' => $dir,
            ];
        }
        return $pathChecks;
    }

    /**
     * 指定スコープの設定 JSON を検証し、未知キーを保持しつつアトミック保存する。
     * 入力はドット記法キー（例: 'site.defaultTitle'）または階層オブジェクトのどちらでも受け付ける。
     */
    public function saveConfig(array $incoming, string $scope = 'site'): array
    {
        $scopeFiles = $this->configScopeFiles();
        if (!isset($scopeFiles[$scope])) {
            throw new InvalidArgumentException("不正な設定スコープです: $scope");
        }
        $targetPath = $scopeFiles[$scope];
        $existing = is_file($targetPath)
            ? loadConfigJson($targetPath)
            : ($scope === 'studio' ? self::loadStudioConfig($targetPath) : ['configVer' => MGH_CONFIG_VER]);

        $merged = $existing;
        $existingVer = (string) ($existing['configVer'] ?? MGH_CONFIG_VER);
        $merged['configVer'] = isSupportedConfigVersion($existingVer) ? $existingVer : MGH_CONFIG_VER;
        foreach ($incoming as $k => $v) {
            if ($k === 'configVer') {
                if (is_string($v) && isSupportedConfigVersion($v)) {
                    $merged['configVer'] = $v;
                }
                continue;
            }
            if (is_string($k) && str_contains($k, '.')) {
                self::setNestedValue($merged, $k, $v);
            } elseif (is_array($v) && isset($merged[$k]) && is_array($merged[$k]) && $k !== 'replaceWord') {
                $merged[$k] = array_replace($merged[$k], $v);
            } else {
                $merged[$k] = $v;
            }
        }

        // accessReport.excludeContents が文字列で送られた場合は配列へ正規化する
        if ($scope === 'site' && isset($merged['accessReport']) && is_array($merged['accessReport'])
            && array_key_exists('excludeContents', $merged['accessReport']) && is_string($merged['accessReport']['excludeContents'])) {
            $merged['accessReport']['excludeContents'] = array_values(array_filter(
                array_map('trim', explode(',', $merged['accessReport']['excludeContents'])),
                static fn (string $item): bool => $item !== ''
            ));
        }

        $errors = $this->validateConfig($merged, $scope);
        if ($errors !== []) {
            throw new InvalidArgumentException(implode("\n", $errors));
        }

        // replaceWord が空配列なら空オブジェクトとして JSON 出力する
        if (isset($merged['replaceWord']) && is_array($merged['replaceWord']) && $merged['replaceWord'] === []) {
            $merged['replaceWord'] = new \stdClass();
        }

        $dir = dirname($targetPath);
        if (!is_dir($dir)) {
            mkdir($dir, 0777, true);
        }
        $this->atomicWriteJson($targetPath, $merged);
        return [
            'scope' => $scope,
            'config' => $this->getConfigData($scope),
            'check' => $this->runCheck(),
        ];
    }

    /**
     * 旧バージョンの設定ファイル（site / studio）を最新 configVer (2.1.0) へ変換してアトミック保存する。
     */
    public function upgradeConfig(string $scope = 'site'): array
    {
        $scopeFiles = $this->configScopeFiles();
        if (!isset($scopeFiles[$scope])) {
            throw new InvalidArgumentException("不正な設定スコープです: $scope");
        }
        $targetPath = $scopeFiles[$scope];
        if (!is_file($targetPath)) {
            throw new RuntimeException("設定ファイルが見つかりません: $targetPath");
        }
        $existing = loadConfigJson($targetPath);
        $fromVer = (string) ($existing['configVer'] ?? '');
        $upgraded = $existing;
        $upgraded['configVer'] = MGH_CONFIG_VER;

        if ($scope === 'site') {
            if (!isset($upgraded['site']) || !is_array($upgraded['site'])) {
                $upgraded['site'] = [];
            }
            if (!array_key_exists('templateTablet', $upgraded['site'])) {
                $upgraded['site']['templateTablet'] = '';
            }
            if (!array_key_exists('templateMobile', $upgraded['site'])) {
                $upgraded['site']['templateMobile'] = '';
            }
            if (!isset($upgraded['responsive']) || !is_array($upgraded['responsive'])) {
                $upgraded['responsive'] = [
                    'enabled' => true,
                    'tabletMaxWidth' => 1024,
                    'mobileMaxWidth' => 767,
                ];
            } else {
                $upgraded['responsive'] = array_replace([
                    'enabled' => true,
                    'tabletMaxWidth' => 1024,
                    'mobileMaxWidth' => 767,
                ], $upgraded['responsive']);
            }
            if (isset($upgraded['replaceWord']) && is_array($upgraded['replaceWord']) && $upgraded['replaceWord'] === []) {
                $upgraded['replaceWord'] = new \stdClass();
            }
        }

        $errors = $this->validateConfig($upgraded, $scope);
        if ($errors !== []) {
            throw new InvalidArgumentException(implode("\n", $errors));
        }
        $this->atomicWriteJson($targetPath, $upgraded);

        return [
            'ok' => true,
            'scope' => $scope,
            'fromVer' => $fromVer,
            'toVer' => MGH_CONFIG_VER,
            'configPath' => $targetPath,
            'config' => $this->getConfigData($scope),
            'site' => $this->getSiteSummary(),
        ];
    }

    /**
     * 指定スコープの階層設定 JSON の型・必須・範囲・正規表現・configVer を検証する。
     *
     * @return list<string>
     */
    public function validateConfig(array $config, string $scope = 'site'): array
    {
        $errors = [];
        $ver = $config['configVer'] ?? null;
        if (!is_string($ver) || !isSupportedConfigVersion($ver)) {
            $errors[] = "'configVer' は '" . MGH_CONFIG_VER . "'（または互換バージョン '2.0.0'）を指定してください。";
        }

        $schemas = self::configSchemaByScope();
        $schema = $schemas[$scope] ?? self::configSchema();

        foreach ($schema as $dotKey => $meta) {
            $exists = false;
            $val = self::getNestedValue($config, $dotKey, $exists);
            if ($meta['required'] && !$exists) {
                $errors[] = "必須項目 '$dotKey' が設定されていません。";
                continue;
            }
            if (!$exists) {
                continue;
            }
            switch ($meta['type']) {
                case 'string':
                    if (!is_string($val)) {
                        $errors[] = "'$dotKey' は文字列で指定してください。";
                    }
                    break;
                case 'boolean':
                    if (!is_bool($val)) {
                        $errors[] = "'$dotKey' は真偽値（true / false）で指定してください。";
                    }
                    break;
                case 'integer':
                    if (!is_int($val)) {
                        $errors[] = "'$dotKey' は整数で指定してください。";
                    } elseif (isset($meta['min']) && $val < $meta['min']) {
                        $errors[] = "'$dotKey' は {$meta['min']} 以上で指定してください。";
                    } elseif (isset($meta['max']) && $val > $meta['max']) {
                        $errors[] = "'$dotKey' は {$meta['max']} 以下で指定してください。";
                    }
                    break;
                case 'number':
                    if (!is_int($val) && !is_float($val)) {
                        $errors[] = "'$dotKey' は数値で指定してください。";
                    } elseif (isset($meta['min']) && $val < $meta['min']) {
                        $errors[] = "'$dotKey' は {$meta['min']} 以上で指定してください。";
                    }
                    break;
                case 'object':
                    if (!is_array($val) && !($val instanceof \stdClass)) {
                        $errors[] = "'$dotKey' はオブジェクト（キーと文字列値の組）で指定してください。";
                    }
                    break;
                case 'string_list':
                    if (!is_array($val)) {
                        $errors[] = "'$dotKey' は文字列の配列で指定してください。";
                    } else {
                        foreach ($val as $item) {
                            if (!is_string($item)) {
                                $errors[] = "'$dotKey' の各要素は文字列で指定してください。";
                                break;
                            }
                        }
                    }
                    break;
            }
        }

        if ($scope === 'studio') {
            $host = self::getNestedValue($config, 'server.host');
            if (is_string($host) && $host !== '127.0.0.1') {
                $errors[] = "セキュリティ保護のため、mghstudio の 'server.host' は '127.0.0.1' のみ指定できます。";
            }
        }
        if ($scope === 'site') {
            $endpoint = self::getNestedValue($config, 'site.endpoint');
            if (is_string($endpoint) && $endpoint !== '' && !str_starts_with($endpoint, '/')) {
                $errors[] = "'site.endpoint' は空文字または '/' で始まるパスプレフィックスで指定してください。";
            }
            $docTypeRule = self::getNestedValue($config, 'site.docTypeRule');
            if (is_string($docTypeRule) && $docTypeRule !== '') {
                if (@preg_match('~' . str_replace('~', '\~', $docTypeRule) . '~', '') === false) {
                    $errors[] = "'site.docTypeRule' の正規表現が不正です。";
                }
            }
            $accessLogFile = self::getNestedValue($config, 'accessReport.logFile');
            $accessLogCount = self::getNestedValue($config, 'accessReport.logCount');
            if (is_string($accessLogFile) && $accessLogFile !== '' && (!is_int($accessLogCount) || $accessLogCount < 1)) {
                $errors[] = "'accessReport.logFile' が有効な場合、'accessReport.logCount' は 1 以上の整数が必要です。";
            }
            $mobileMax = self::getNestedValue($config, 'responsive.mobileMaxWidth');
            $tabletMax = self::getNestedValue($config, 'responsive.tabletMaxWidth');
            if (is_int($mobileMax) && is_int($tabletMax) && $mobileMax >= $tabletMax) {
                $errors[] = "'responsive.mobileMaxWidth' は 'responsive.tabletMaxWidth' より小さい値にしてください。";
            }
            if (isset($config['replaceWord']) && is_array($config['replaceWord'])) {
                foreach ($config['replaceWord'] as $pattern => $replacement) {
                    if (!is_string($pattern) || $pattern === '' || !is_string($replacement)) {
                        $errors[] = "'replaceWord' のキーと値は文字列で指定してください。";
                        break;
                    }
                    if (@preg_match('~' . str_replace('~', '\~', $pattern) . '~', '') === false) {
                        $errors[] = "'replaceWord' の正規表現 '$pattern' が不正です。";
                    }
                }
            }
        }

        return $errors;
    }

    /**
     * mghtable.json 全体を取得する。
     */
    public function getTableData(): array
    {
        $all = $this->loadAll();
        return [
            'tablePath' => $all['tablePath'],
            'table' => $all['rawTable'],
        ];
    }

    /**
     * mghtable.json 全体を検証して保存する。
     */
    public function saveTable(array $table): array
    {
        $all = $this->loadAll();
        if (!isset($table['groups']) || !is_array($table['groups']) || !isset($table['pages']) || !is_array($table['pages'])) {
            throw new InvalidArgumentException('mghtable.json には groups 配列と pages 配列が必要です。');
        }
        if (!isset($table['version']) || !is_string($table['version'])) {
            $table['version'] = (string) ($all['rawTable']['version'] ?? '2.1.0');
        }
        foreach ($table['pages'] as $row) {
            if (!is_array($row)) {
                throw new InvalidArgumentException('pages の各要素はオブジェクトである必要があります。');
            }
            if (isset($row['pageid']) && is_string($row['pageid']) && $row['pageid'] !== '') {
                $this->assertSafeContentId($row['pageid']);
            }
            if (isset($row['contents']) && is_array($row['contents'])) {
                foreach (array_keys($row['contents']) as $cid) {
                    $this->assertSafeContentId((string) $cid);
                }
            }
        }
        $table['groups'] = array_values($table['groups']);
        $table['pages'] = array_values($table['pages']);

        $this->atomicWriteJson($all['tablePath'], $table);
        return [
            'site' => $this->getSiteSummary(),
        ];
    }

    /**
     * グループの追加または更新。
     */
    public function upsertGroup(array $group, ?int $index = null, ?string $insertAfterGroupId = null): array
    {
        $all = $this->loadAll();
        $table = $all['rawTable'];
        $groups = array_values($table['groups'] ?? []);

        $normalized = $this->normalizeGroupRecord($group);
        if ($index !== null && array_key_exists($index, $groups)) {
            $old = $groups[$index];
            $groups[$index] = $normalized;
            // 親が変わった・level が変わった場合、直下子孫の level を追従させる
            $oldId = (string) ($old['groupid'] ?? '');
            $newId = (string) ($normalized['groupid'] ?? '');
            if ($oldId !== '' && $oldId !== $newId) {
                foreach ($groups as &$g) {
                    if (($g['parent'] ?? '') === $oldId) {
                        $g['parent'] = $newId;
                    }
                }
                unset($g);
            }
            $groups = $this->recalculateLevels($groups);
        } else {
            // 新規追加：親グループのサブツリー末尾に挿入（insertAfterGroupId 指定時はその後ろ）
            $insertPos = count($groups);
            if ($insertAfterGroupId !== null && $insertAfterGroupId !== '') {
                foreach ($groups as $i => $g) {
                    if (($g['groupid'] ?? '') === $insertAfterGroupId) {
                        $insertPos = $i + 1;
                        break;
                    }
                }
            } elseif (($normalized['parent'] ?? '') !== '') {
                $insertPos = $this->findSubtreeEndIndex($groups, (string) $normalized['parent']);
            }
            array_splice($groups, $insertPos, 0, [$normalized]);
            $groups = $this->recalculateLevels($groups);
        }

        $table['groups'] = $groups;
        return $this->saveTable($table);
    }

    /**
     * グループの削除（インデックス指定）。
     */
    public function deleteGroup(int $index): array
    {
        $all = $this->loadAll();
        $table = $all['rawTable'];
        $groups = array_values($table['groups'] ?? []);
        if (!isset($groups[$index])) {
            throw new InvalidArgumentException("指定されたグループインデックスが見つかりません: $index");
        }
        if (($groups[$index]['groupid'] ?? '') === 'root' && ($groups[$index]['level'] ?? -1) === 0) {
            throw new InvalidArgumentException('root グループは削除できません。');
        }
        array_splice($groups, $index, 1);
        $table['groups'] = $groups;
        return $this->saveTable($table);
    }

    /**
     * グループの順序移動（上下移動）。
     */
    public function moveGroup(int $index, int $direction): array
    {
        $all = $this->loadAll();
        $table = $all['rawTable'];
        $groups = array_values($table['groups'] ?? []);
        $target = $index + ($direction < 0 ? -1 : 1);
        if (!isset($groups[$index]) || !isset($groups[$target]) || $index === 0 || $target === 0) {
            return ['site' => $this->getSiteSummary()];
        }
        [$groups[$index], $groups[$target]] = [$groups[$target], $groups[$index]];
        $table['groups'] = $groups;
        return $this->saveTable($table);
    }

    /**
     * コンテンツの追加または更新。
     */
    public function upsertContent(array $content, ?int $index = null): array
    {
        $all = $this->loadAll();
        $table = $all['rawTable'];
        $pages = array_values($table['pages'] ?? []);

        $normalized = $this->normalizeContentRecord($content);
        if (isset($normalized['pageid']) && $normalized['pageid'] !== '') {
            $this->assertSafeContentId((string) $normalized['pageid']);
        }
        foreach (array_keys($normalized['contents'] ?? []) as $cid) {
            $this->assertSafeContentId((string) $cid);
        }

        if ($index !== null && array_key_exists($index, $pages)) {
            $pages[$index] = $normalized;
        } else {
            // 同一グループの末尾へ挿入
            $insertPos = count($pages);
            $gid = (string) ($normalized['groupid'] ?? '');
            if ($gid !== '') {
                $lastSame = null;
                foreach ($pages as $i => $row) {
                    if (($row['groupid'] ?? '') === $gid) {
                        $lastSame = $i;
                    }
                }
                if ($lastSame !== null) {
                    $insertPos = $lastSame + 1;
                }
            }
            array_splice($pages, $insertPos, 0, [$normalized]);
        }

        $table['pages'] = $pages;
        return $this->saveTable($table);
    }

    /**
     * ページの削除（インデックス指定）。
     */
    public function deleteContent(int $index): array
    {
        $all = $this->loadAll();
        $table = $all['rawTable'];
        $pages = array_values($table['pages'] ?? []);
        if (!isset($pages[$index])) {
            throw new InvalidArgumentException("指定されたページインデックスが見つかりません: $index");
        }
        array_splice($pages, $index, 1);
        $table['pages'] = $pages;
        return $this->saveTable($table);
    }

    /**
     * ページの順序移動（同グループ内の上下移動）。
     */
    public function moveContent(int $index, int $direction): array
    {
        $all = $this->loadAll();
        $table = $all['rawTable'];
        $pages = array_values($table['pages'] ?? []);
        if (!isset($pages[$index])) {
            return ['site' => $this->getSiteSummary()];
        }
        $gid = (string) ($pages[$index]['groupid'] ?? '');
        $step = $direction < 0 ? -1 : 1;
        $target = $index + $step;
        while (isset($pages[$target]) && (string) ($pages[$target]['groupid'] ?? '') !== $gid) {
            $target += $step;
        }
        if (!isset($pages[$target])) {
            return ['site' => $this->getSiteSummary()];
        }
        [$pages[$index], $pages[$target]] = [$pages[$target], $pages[$index]];
        $table['pages'] = $pages;
        return $this->saveTable($table);
    }

    /**
     * mghtool check -gcr 相当の整合性チェックを構造化 JSON で返す。
     *
     * @param list<string> $checks
     */
    public function runCheck(array $checks = ['g', 'c', 'r'], ?array $resolvedConfig = null, ?array $resolvedTable = null): array
    {
        if ($resolvedConfig === null || $resolvedTable === null) {
            $all = $this->loadAll();
            $resolvedConfig = $all['resolvedConfig'];
            $resolvedTable = $all['resolvedTable'];
        }

        $items = [];
        $summary = [
            'groupCount' => count($resolvedTable['groups'] ?? []),
            'contentCount' => count($resolvedTable['pages'] ?? []),
            'errorCount' => 0,
            'warningCount' => 0,
            'routeOk' => true,
        ];

        $groups = $resolvedTable['groups'] ?? [];
        $pages = $resolvedTable['pages'] ?? [];

        if (in_array('g', $checks, true)) {
            $counts = array_count_values(array_column($groups, 'groupid'));
            $hasRoot = false;
            foreach ($groups as $idx => $row) {
                $id = (string) ($row['groupid'] ?? '');
                $parent = (string) ($row['parent'] ?? '');
                foreach (['level' => 'E001', 'parent' => 'E002', 'groupid' => 'E003'] as $key => $code) {
                    if (($row[$key] ?? '') === '' && !($key === 'parent' && $id === 'root')) {
                        $items[] = [
                            'code' => $code,
                            'severity' => 'error',
                            'scope' => 'group',
                            'targetId' => $id,
                            'rowIndex' => $idx,
                            'key' => $key,
                            'message' => "$code: '$key' が設定されていません。",
                        ];
                    }
                }
                if ($id === 'root') {
                    if ($hasRoot) {
                        $items[] = [
                            'code' => 'E004',
                            'severity' => 'error',
                            'scope' => 'group',
                            'targetId' => $id,
                            'rowIndex' => $idx,
                            'key' => 'groupid',
                            'message' => 'E004: root グループは１つしか設定できません。',
                        ];
                    } else {
                        $hasRoot = true;
                        if ((string) ($row['level'] ?? '') !== '0') {
                            $items[] = [
                                'code' => 'E005',
                                'severity' => 'error',
                                'scope' => 'group',
                                'targetId' => $id,
                                'rowIndex' => $idx,
                                'key' => 'level',
                                'message' => 'E005: root グループの level は必ず 0 にして下さい。',
                            ];
                        }
                    }
                } else {
                    if ($id !== '' && $id === $parent) {
                        $items[] = [
                            'code' => 'E006',
                            'severity' => 'error',
                            'scope' => 'group',
                            'targetId' => $id,
                            'rowIndex' => $idx,
                            'key' => 'parent',
                            'message' => 'E006: groupid と parent は同じにはできません。',
                        ];
                    }
                    if (!isset($counts[$parent])) {
                        $items[] = [
                            'code' => 'E007',
                            'severity' => 'error',
                            'scope' => 'group',
                            'targetId' => $id,
                            'rowIndex' => $idx,
                            'key' => 'parent',
                            'message' => "E007: 存在しないグループが parent に設定されています。 \"$parent\"",
                        ];
                    }
                }
                if (($counts[$id] ?? 0) > 1) {
                    $items[] = [
                        'code' => 'E008',
                        'severity' => 'error',
                        'scope' => 'group',
                        'targetId' => $id,
                        'rowIndex' => $idx,
                        'key' => 'groupid',
                        'message' => 'E008: groupid が一意ではありません。',
                    ];
                }
                if (!$hasRoot) {
                    $items[] = [
                        'code' => 'E009',
                        'severity' => 'error',
                        'scope' => 'group',
                        'targetId' => $id,
                        'rowIndex' => $idx,
                        'key' => 'groupid',
                        'message' => 'E009: root グループを必ず定義して下さい。',
                    ];
                }
                if (array_key_exists('contents', $row) && $row['contents'] !== null) {
                    $gContents = $row['contents'];
                    if (!is_array($gContents) || $gContents === [] || array_is_list($gContents)) {
                        $items[] = [
                            'code' => 'E010',
                            'severity' => 'error',
                            'scope' => 'group',
                            'targetId' => $id,
                            'rowIndex' => $idx,
                            'key' => 'contents',
                            'message' => "E010: グループの 'contents' は 1 件以上のエントリを持つオブジェクトである必要があります。",
                        ];
                    } else {
                        foreach ($gContents as $cid => $entry) {
                            if (!is_string($cid) || trim($cid) === '' || !is_array($entry) || ($entry !== [] && array_is_list($entry))) {
                                $items[] = [
                                    'code' => 'E010',
                                    'severity' => 'error',
                                    'scope' => 'group',
                                    'targetId' => $id,
                                    'rowIndex' => $idx,
                                    'key' => 'contents',
                                    'message' => 'E010: group.contents 内に不正なコンテンツパターンが含まれています。',
                                ];
                                break;
                            }
                        }
                    }
                }
            }
        }

        if (in_array('c', $checks, true)) {
            $counts = array_count_values(array_column($pages, 'pageid'));
            $groupMap = array_fill_keys(array_column($groups, 'groupid'), true);
            foreach ($pages as $idx => $row) {
                $id = (string) ($row['pageid'] ?? '');
                $group = (string) ($row['groupid'] ?? '');
                $template = (string) ($row['template'] ?? '');
                $contentsMap = $row['contents'] ?? null;
                $hasValidContents = is_array($contentsMap) && $contentsMap !== [] && !array_is_list($contentsMap);
                $allContentsHaveTemplate = $hasValidContents;
                if ($hasValidContents) {
                    foreach ($contentsMap as $entry) {
                        if (!is_array($entry) || trim((string) ($entry['template'] ?? '')) === '') {
                            $allContentsHaveTemplate = false;
                            break;
                        }
                    }
                }
                foreach (['groupid' => 'E101', 'pageid' => 'E102'] as $key => $code) {
                    if (($row[$key] ?? '') === '') {
                        $items[] = [
                            'code' => $code,
                            'severity' => 'error',
                            'scope' => 'content',
                            'targetId' => $id,
                            'rowIndex' => $idx,
                            'key' => $key,
                            'message' => "$code: '$key' が設定されていません。",
                        ];
                    }
                }
                if ($template === '' && !$allContentsHaveTemplate) {
                    $items[] = [
                        'code' => 'E103',
                        'severity' => 'error',
                        'scope' => 'content',
                        'targetId' => $id,
                        'rowIndex' => $idx,
                        'key' => 'template',
                        'message' => "E103: 'template' が設定されていません。",
                    ];
                }
                if (!isset($groupMap[$group])) {
                    $items[] = [
                        'code' => 'E104',
                        'severity' => 'error',
                        'scope' => 'content',
                        'targetId' => $id,
                        'rowIndex' => $idx,
                        'key' => 'groupid',
                        'message' => "E104: 存在しないグループが groupid に設定されています。 '$group'",
                    ];
                }
                foreach (['template', 'templateTablet', 'templateMobile'] as $tplKey) {
                    $tplVal = trim((string) ($row[$tplKey] ?? ''));
                    if ($tplVal !== '' && !is_file(absolutePath($resolvedConfig['docRoot'], $tplVal))) {
                        $items[] = [
                            'code' => 'E105',
                            'severity' => 'error',
                            'scope' => 'content',
                            'targetId' => $id,
                            'rowIndex' => $idx,
                            'key' => $tplKey,
                            'message' => "E105: 存在しないファイルが $tplKey に設定されています。 '$tplVal'",
                        ];
                    }
                }
                if (($counts[$id] ?? 0) > 1) {
                    $items[] = [
                        'code' => 'E106',
                        'severity' => 'error',
                        'scope' => 'content',
                        'targetId' => $id,
                        'rowIndex' => $idx,
                        'key' => 'pageid',
                        'message' => 'E106: pageid が一意ではありません。',
                    ];
                }
                if (!$hasValidContents) {
                    $items[] = [
                        'code' => 'E108',
                        'severity' => 'error',
                        'scope' => 'content',
                        'targetId' => $id,
                        'rowIndex' => $idx,
                        'key' => 'contents',
                        'message' => "E108: 'contents' が設定されていません。",
                    ];
                } else {
                    $defaultCount = 0;
                    foreach ($contentsMap as $cid => $entry) {
                        if (!is_array($entry)) {
                            continue;
                        }
                        if (($entry['default'] ?? false) === true) {
                            ++$defaultCount;
                        }
                        foreach ($entry as $key => $value) {
                            if ($key === 'template') {
                                if (is_string($value) && trim($value) !== '' && !is_file(absolutePath($resolvedConfig['docRoot'], $value))) {
                                    $items[] = [
                                        'code' => 'E105',
                                        'severity' => 'error',
                                        'scope' => 'content',
                                        'targetId' => $id,
                                        'rowIndex' => $idx,
                                        'key' => "$cid.template",
                                        'message' => "E105: 存在しないファイルが template に設定されています。 '$value'",
                                    ];
                                }
                                continue;
                            }
                            if (is_string($value) && str_contains($value, '.htm') && !is_file(absolutePath($resolvedConfig['docRoot'], $value))) {
                                $items[] = [
                                    'code' => 'W107',
                                    'severity' => 'warning',
                                    'scope' => 'content',
                                    'targetId' => $id,
                                    'rowIndex' => $idx,
                                    'key' => "$cid.$key",
                                    'message' => "W107: 存在しないファイルが $cid.$key に設定されています。 '$value'",
                                ];
                            }
                        }
                    }
                    if ($defaultCount > 1) {
                        $items[] = [
                            'code' => 'E109',
                            'severity' => 'error',
                            'scope' => 'content',
                            'targetId' => $id,
                            'rowIndex' => $idx,
                            'key' => 'contents',
                            'message' => 'E109: contents 内で default: true が複数指定されています。',
                        ];
                    }
                }
            }
        }

        if (in_array('r', $checks, true)) {
            if (($groups[0]['level'] ?? null) !== 0) {
                $summary['routeOk'] = false;
                $items[] = [
                    'code' => 'E201',
                    'severity' => 'error',
                    'scope' => 'route',
                    'targetId' => (string) ($groups[0]['groupid'] ?? ''),
                    'rowIndex' => 0,
                    'key' => 'level',
                    'message' => 'E201: 先頭に必ず level 0 を定義してください。',
                ];
            } elseif (($groups[0]['groupid'] ?? '') !== 'root') {
                $summary['routeOk'] = false;
                $items[] = [
                    'code' => 'E202',
                    'severity' => 'error',
                    'scope' => 'route',
                    'targetId' => (string) ($groups[0]['groupid'] ?? ''),
                    'rowIndex' => 0,
                    'key' => 'groupid',
                    'message' => 'E202: 先頭に必ず root グループを定義してください。',
                ];
            } else {
                $route = [0 => 'root'];
                $previous = 1;
                foreach (array_slice($groups, 1, null, true) as $idx => $row) {
                    $level = (int) ($row['level'] ?? 0);
                    $id = (string) ($row['groupid'] ?? '');
                    $parent = (string) ($row['parent'] ?? '');
                    if (($route[$level - 1] ?? null) !== $parent) {
                        $summary['routeOk'] = false;
                        $items[] = [
                            'code' => 'E203',
                            'severity' => 'error',
                            'scope' => 'route',
                            'targetId' => $id,
                            'rowIndex' => $idx,
                            'key' => 'parent',
                            'message' => "E203: 親グループが一致しません。 ($id [parent=$parent])",
                        ];
                        break;
                    }
                    if ($level > $previous + 1) {
                        $summary['routeOk'] = false;
                        $items[] = [
                            'code' => 'E204',
                            'severity' => 'error',
                            'scope' => 'route',
                            'targetId' => $id,
                            'rowIndex' => $idx,
                            'key' => 'level',
                            'message' => "E204: レベルは必ず１ずつ移動してください。 ($id [level=$level])",
                        ];
                        break;
                    }
                    $route[$level] = $id;
                    $previous = $level;
                }
            }
        }

        foreach ($items as $item) {
            if ($item['severity'] === 'warning') {
                ++$summary['warningCount'];
            } else {
                ++$summary['errorCount'];
            }
        }

        return [
            'summary' => $summary,
            'items' => $items,
            'checkedAt' => date(DATE_ATOM),
        ];
    }

    /**
     * docRoot 配下の template/・contents/ 内の HTML ファイル一覧を返す（フォームサジェスト用）。
     */
    public function listHtmlAssets(): array
    {
        $all = $this->loadAll();
        $docRoot = rtrim($all['resolvedConfig']['docRoot'], '/');
        $templates = [];
        $contents = [];

        foreach (['template' => &$templates, 'contents' => &$contents] as $dir => &$bucket) {
            $base = $docRoot . '/' . $dir;
            if (!is_dir($base)) {
                continue;
            }
            $iter = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS)
            );
            foreach ($iter as $file) {
                if (!$file->isFile() || $file->isLink()) {
                    continue;
                }
                $ext = strtolower($file->getExtension());
                if (!in_array($ext, ['html', 'htm', 'css', 'js'], true)) {
                    continue;
                }
                $full = str_replace('\\', '/', $file->getPathname());
                $bucket[] = ltrim(substr($full, strlen($docRoot)), '/');
            }
            sort($bucket);
        }
        unset($bucket);

        return ['template' => $templates, 'contents' => $contents];
    }

    /**
     * 選択中サイト配下の全ディレクトリ・ファイルツリーと、各ファイルへの参照元逆引きマップを返す。
     */
    public function getSiteFilesPayload(): array
    {
        $all = $this->loadAll();
        $siteRoot = rtrim(canonicalPath($this->siteDir), '/');
        $existingFiles = [];
        $dirCount = 0;

        $tree = $this->scanSiteDirectoryTree($siteRoot, '', $existingFiles, $dirCount);
        $references = $this->buildFileReferenceMap($all, $siteRoot, $existingFiles);

        $totalFiles = count($existingFiles);
        $unreferencedCount = 0;
        $attachRefs = function (array &$nodes) use (&$attachRefs, $references, &$unreferencedCount): void {
            foreach ($nodes as &$node) {
                if ($node['type'] === 'dir') {
                    $attachRefs($node['children']);
                    continue;
                }
                $refs = $references[$node['path']] ?? [];
                $refCount = count($refs);
                $node['referenceCount'] = $refCount;
                $node['unreferenced'] = $refCount === 0;
                if ($refCount === 0) {
                    ++$unreferencedCount;
                }
            }
            unset($node);
        };
        $attachRefs($tree);

        return [
            'siteName' => basename($this->siteDir),
            'siteDir' => $this->siteDir,
            'summary' => [
                'totalFiles' => $totalFiles,
                'totalDirs' => $dirCount,
                'unreferencedCount' => $unreferencedCount,
            ],
            'tree' => $tree,
            'references' => $references,
        ];
    }

    /**
     * サイト配下の任意テキストファイルを読み取り専用で取得する（最大 2MB）。
     */
    public function readSiteFileContent(string $relPath): array
    {
        $full = $this->assertSiteFilePath($relPath, mustExist: true);
        if (!is_file($full)) {
            throw new InvalidArgumentException("ファイルが見つかりません: $relPath");
        }
        $normalizedRel = $this->normalizeSiteRelativePath($relPath);
        $size = filesize($full) ?: 0;
        $maxBytes = 2 * 1024 * 1024;
        $truncated = $size > $maxBytes;
        $raw = $truncated ? (string) @file_get_contents($full, false, null, 0, $maxBytes) : (string) @file_get_contents($full);
        $isBinary = str_contains($raw, "\0");
        $content = '';
        if (!$isBinary) {
            $content = preg_match('//u', $raw) ? $raw : (mb_convert_encoding($raw, 'UTF-8', 'UTF-8,SJIS-win,CP932,EUC-JP,ISO-8859-1') ?: $raw);
        }

        return [
            'path' => $normalizedRel,
            'fileType' => self::classifyFileType($normalizedRel),
            'size' => $size,
            'mtime' => filemtime($full) ?: 0,
            'isBinary' => $isBinary,
            'truncated' => $truncated,
            'editable' => $this->isEditableSiteFile($normalizedRel),
            'content' => $content,
        ];
    }

    /**
     * サイト配下の画像ファイルをプレビュー配信用に安全に解決する。
     *
     * @return array{path: string, mime: string}|null
     */
    public function resolveSiteFileRaw(string $relPath): ?array
    {
        try {
            $full = $this->assertSiteFilePath($relPath, mustExist: true);
        } catch (InvalidArgumentException) {
            return null;
        }
        if (!is_file($full)) {
            return null;
        }
        $ext = strtolower(pathinfo($full, PATHINFO_EXTENSION));
        $imageMimes = [
            'avif' => 'image/avif',
            'bmp' => 'image/bmp',
            'gif' => 'image/gif',
            'ico' => 'image/vnd.microsoft.icon',
            'jpeg' => 'image/jpeg',
            'jpg' => 'image/jpeg',
            'png' => 'image/png',
            'svg' => 'image/svg+xml; charset=utf-8',
            'webp' => 'image/webp',
        ];
        if (!isset($imageMimes[$ext])) {
            return null;
        }
        return ['path' => $full, 'mime' => $imageMimes[$ext]];
    }

    /**
     * テンプレート付きで新規ファイル（html / css / js）を作成する。
     */
    public function createSiteFile(string $relPath, string $templateKind = 'html_content', string $title = ''): array
    {
        $normalizedRel = $this->normalizeSiteRelativePath($relPath);
        $allowedKinds = [
            'html_content' => ['html', 'htm'],
            'html_template' => ['html', 'htm'],
            'html_banner' => ['html', 'htm'],
            'css' => ['css'],
            'js' => ['js'],
        ];
        if (!isset($allowedKinds[$templateKind])) {
            throw new InvalidArgumentException("不正なテンプレート種別です: $templateKind");
        }

        $ext = strtolower(pathinfo($normalizedRel, PATHINFO_EXTENSION));
        if (!in_array($ext, $allowedKinds[$templateKind], true)) {
            $expected = implode(', .', $allowedKinds[$templateKind]);
            throw new InvalidArgumentException("選択されたテンプレート種別では拡張子 .$expected を指定してください: $normalizedRel");
        }

        $full = $this->assertSiteFilePath($normalizedRel, mustExist: false);
        if (file_exists($full)) {
            throw new InvalidArgumentException("同名のファイルまたはフォルダが既に存在します: $normalizedRel");
        }
        if ($this->isProtectedSiteFile($normalizedRel)) {
            throw new InvalidArgumentException("保護された設定ファイルは上書き作成できません: $normalizedRel");
        }

        $content = self::buildFileTemplateContent($templateKind, $title !== '' ? $title : pathinfo($normalizedRel, PATHINFO_FILENAME));
        $dir = dirname($full);
        if (!is_dir($dir) && !mkdir($dir, 0777, true) && !is_dir($dir)) {
            throw new RuntimeException("親ディレクトリを作成できません: $dir");
        }

        $tmp = $full . '.tmp.' . bin2hex(random_bytes(4));
        file_put_contents($tmp, $content);
        if (!@rename($tmp, $full)) {
            @unlink($tmp);
            throw new RuntimeException("ファイルを作成できませんでした: $normalizedRel");
        }

        return [
            'created' => $normalizedRel,
            'editable' => $this->isEditableSiteFile($normalizedRel),
            'viewMode' => $this->resolveFileViewMode($normalizedRel),
            'files' => $this->getSiteFilesPayload(),
            'check' => $this->runCheck(),
        ];
    }

    /**
     * サイト配下の指定ファイルを単一または複数一括削除する。
     *
     * @param list<string> $relPaths
     */
    public function deleteSiteFiles(array $relPaths): array
    {
        if ($relPaths === []) {
            throw new InvalidArgumentException('削除対象のファイルを 1 件以上指定してください。');
        }
        $targets = [];
        $seen = [];
        foreach ($relPaths as $rawPath) {
            if (!is_string($rawPath) || trim($rawPath) === '') {
                throw new InvalidArgumentException('不正なファイルパスが含まれています。');
            }
            $normalized = $this->normalizeSiteRelativePath($rawPath);
            $key = strtolower($normalized);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;

            if ($this->isProtectedSiteFile($normalized)) {
                throw new InvalidArgumentException("サイト必須ファイルは削除できません: $normalized");
            }
            $full = $this->assertSiteFilePath($normalized, mustExist: true);
            if (!is_file($full) || is_link($full)) {
                throw new InvalidArgumentException("削除対象は通常ファイルのみ指定できます: $normalized");
            }
            $targets[] = ['rel' => $normalized, 'full' => $full];
        }

        $deleted = [];
        foreach ($targets as $t) {
            if (!@unlink($t['full'])) {
                throw new RuntimeException("ファイルを削除できませんでした: {$t['rel']}");
            }
            $deleted[] = $t['rel'];
        }

        return [
            'deleted' => $deleted,
            'files' => $this->getSiteFilesPayload(),
            'check' => $this->runCheck(),
        ];
    }

    /**
     * サイトディレクトリ配下を再帰走査してツリー配列を構築する。
     *
     * @param array<string, string> $existingFilesMap 小文字正規化パス => 実相対パス
     * @return list<array<string, mixed>>
     */
    private function scanSiteDirectoryTree(string $absDir, string $relPrefix, array &$existingFilesMap, int &$dirCount): array
    {
        $entries = @scandir($absDir);
        if ($entries === false) {
            return [];
        }
        $dirs = [];
        $files = [];
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $full = $absDir . '/' . $entry;
            if (is_link($full)) {
                continue;
            }
            $rel = $relPrefix === '' ? $entry : ($relPrefix . '/' . $entry);
            if (is_dir($full)) {
                $dirs[] = ['name' => $entry, 'rel' => $rel, 'full' => $full];
            } elseif (is_file($full)) {
                $files[] = ['name' => $entry, 'rel' => $rel, 'full' => $full];
            }
        }

        usort($dirs, static fn (array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));
        usort($files, static fn (array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));

        $nodes = [];
        foreach ($dirs as $d) {
            ++$dirCount;
            $nodes[] = [
                'name' => $d['name'],
                'path' => $d['rel'],
                'type' => 'dir',
                'folderKind' => self::classifyFolderKind($d['rel']),
                'children' => $this->scanSiteDirectoryTree($d['full'], $d['rel'], $existingFilesMap, $dirCount),
            ];
        }
        foreach ($files as $f) {
            $existingFilesMap[strtolower($f['rel'])] = $f['rel'];
            $fileType = self::classifyFileType($f['rel']);
            $nodes[] = [
                'name' => $f['name'],
                'path' => $f['rel'],
                'type' => 'file',
                'fileType' => $fileType,
                'size' => filesize($f['full']) ?: 0,
                'mtime' => filemtime($f['full']) ?: 0,
                'editable' => $this->isEditableSiteFile($f['rel']),
                'deletable' => !$this->isProtectedSiteFile($f['rel']),
                'viewMode' => $this->resolveFileViewMode($f['rel']),
                'referenceCount' => 0,
                'unreferenced' => true,
            ];
        }
        return $nodes;
    }

    /**
     * サイト内の全ファイルについて参照元一覧（逆引きマップ）を構築する。
     *
     * @param array<string, string> $existingFilesMap 小文字正規化パス => 実相対パス
     * @return array<string, list<array<string, mixed>>>
     */
    private function buildFileReferenceMap(array $all, string $siteRoot, array $existingFilesMap): array
    {
        $refs = [];
        $seenKeys = [];

        $addRef = static function (string $targetRel, array $entry) use (&$refs, &$seenKeys, $existingFilesMap): void {
            $normKey = strtolower($targetRel);
            if (!isset($existingFilesMap[$normKey])) {
                return;
            }
            $canonicalRel = $existingFilesMap[$normKey];
            $dedup = implode('|', [
                $canonicalRel,
                (string) ($entry['sourceType'] ?? ''),
                (string) ($entry['sourcePath'] ?? ''),
                (string) ($entry['contentid'] ?? ''),
                (string) ($entry['key'] ?? ''),
                (string) ($entry['kind'] ?? ''),
                (string) ($entry['line'] ?? ''),
            ]);
            if (isset($seenKeys[$dedup])) {
                return;
            }
            $seenKeys[$dedup] = true;
            $refs[$canonicalRel][] = $entry;
        };

        $toSiteRel = static function (string $absPath) use ($siteRoot): ?string {
            $norm = canonicalPath($absPath);
            $prefix = $siteRoot . '/';
            if (str_starts_with(strtolower($norm), strtolower($prefix))) {
                return substr($norm, strlen($prefix));
            }
            return null;
        };

        $docRoot = rtrim(canonicalPath((string) ($all['resolvedConfig']['docRoot'] ?? $siteRoot)), '/');
        $resolvePathCandidate = static function (string $rawCandidate, string $baseDir) use ($docRoot, $toSiteRel, $existingFilesMap): ?string {
            $clean = trim($rawCandidate, " \t\r\n\"'");
            if ($clean === '' || str_starts_with($clean, '#') || preg_match('~^(?:https?:|mailto:|tel:|javascript:|data:|//)~i', $clean)) {
                return null;
            }
            $clean = preg_replace('~[?#].*$~', '', $clean) ?? $clean;
            $clean = rawurldecode(trim($clean));
            if ($clean === '' || str_contains($clean, "\0")) {
                return null;
            }

            $candidates = [];
            if (str_starts_with($clean, '/')) {
                $candidates[] = canonicalPath($docRoot . $clean);
            } else {
                $candidates[] = canonicalPath(absolutePath($baseDir, $clean));
                $candidates[] = canonicalPath(absolutePath($docRoot, $clean));
            }
            foreach ($candidates as $abs) {
                $rel = $toSiteRel($abs);
                if ($rel !== null && isset($existingFilesMap[strtolower($rel)])) {
                    return $existingFilesMap[strtolower($rel)];
                }
            }
            return null;
        };

        // 1. mghsite.json（システム起点 & 設定参照）
        $configRel = $toSiteRel($this->configPath);
        if ($configRel !== null) {
            $addRef($configRel, [
                'sourceType' => 'system',
                'sourcePath' => $configRel,
                'key' => 'entry',
                'kind' => 'system',
                'raw' => $configRel,
            ]);
        }
        $tableRel = $toSiteRel($all['tablePath']);
        if ($tableRel !== null) {
            $addRef($tableRel, [
                'sourceType' => 'config',
                'sourcePath' => $configRel ?? 'conf/mghsite.json',
                'key' => 'site.tableFile',
                'raw' => (string) ($all['rawConfig']['site']['tableFile'] ?? 'mghtable.json'),
            ]);
        }
        $resolvedCfg = $all['resolvedConfig'];
        $cfgFileKeys = [
            'counter.file' => 'accessCounter',
            'banner.counterFile' => 'bannerCounterFile',
            'accessReport.reportFile' => 'accessReportFile',
        ];
        foreach ($cfgFileKeys as $dotKey => $resolvedKey) {
            $abs = (string) ($resolvedCfg[$resolvedKey] ?? '');
            if ($abs !== '') {
                $rel = $toSiteRel($abs);
                if ($rel !== null) {
                    $addRef($rel, [
                        'sourceType' => 'config',
                        'sourcePath' => $configRel ?? 'conf/mghsite.json',
                        'key' => $dotKey,
                        'raw' => (string) (self::getNestedValue($all['rawConfig'], $dotKey) ?? ''),
                    ]);
                }
            }
        }
        // accessReport.logFile（%s 日付パターンに一致する実ログファイルを紐付け）
        $logPatternAbs = (string) ($resolvedCfg['accessLogFile'] ?? '');
        if ($logPatternAbs !== '') {
            $logPatternRel = $toSiteRel($logPatternAbs);
            if ($logPatternRel !== null) {
                if (str_contains($logPatternRel, '%s')) {
                    $regex = '~^' . str_replace('__PCT_S__', '[^/]+', preg_quote(str_replace('%s', '__PCT_S__', $logPatternRel), '~')) . '$~i';
                    foreach ($existingFilesMap as $actualRel) {
                        if (preg_match($regex, $actualRel) === 1) {
                            $addRef($actualRel, [
                                'sourceType' => 'config',
                                'sourcePath' => $configRel ?? 'conf/mghsite.json',
                                'key' => 'accessReport.logFile',
                                'raw' => (string) (self::getNestedValue($all['rawConfig'], 'accessReport.logFile') ?? ''),
                            ]);
                        }
                    }
                } else {
                    $addRef($logPatternRel, [
                        'sourceType' => 'config',
                        'sourcePath' => $configRel ?? 'conf/mghsite.json',
                        'key' => 'accessReport.logFile',
                        'raw' => (string) (self::getNestedValue($all['rawConfig'], 'accessReport.logFile') ?? ''),
                    ]);
                }
            }
        }
        // lock.dir 配下のロックファイル
        $lockDirAbs = (string) ($resolvedCfg['lockFilePath'] ?? '');
        if ($lockDirAbs !== '') {
            $lockDirRel = $toSiteRel($lockDirAbs);
            if ($lockDirRel !== null) {
                $lockPrefix = rtrim(strtolower($lockDirRel), '/') . '/';
                foreach ($existingFilesMap as $lowerRel => $actualRel) {
                    if (str_starts_with($lowerRel, $lockPrefix) && str_ends_with($lowerRel, '.lock')) {
                        $addRef($actualRel, [
                            'sourceType' => 'config',
                            'sourcePath' => 'mghstudio/conf/mghstudio.json',
                            'key' => 'lock.dir',
                            'raw' => $lockDirRel,
                        ]);
                    }
                }
            }
        }

        // 2. mghtable.json の pages からの参照
        $rawPages = $all['rawTable']['pages'] ?? [];
        $resolvedPages = $all['resolvedTable']['pages'] ?? [];
        $knownMeta = ['caption', 'default', 'lastupd', 'option', 'width'];
        foreach ($rawPages as $idx => $rawRow) {
            $resRow = $resolvedPages[$idx] ?? $rawRow;
            $pid = (string) ($rawRow['pageid'] ?? '');
            $gid = (string) ($rawRow['groupid'] ?? '');
            $defaultCid = \MergeHtml\Core\defaultContentId($rawRow) ?? '';
            $caption = ($defaultCid !== '' && isset($rawRow['contents'][$defaultCid]['caption']))
                ? (string) $rawRow['contents'][$defaultCid]['caption']
                : '';

            foreach (['template', 'templateTablet', 'templateMobile'] as $tplKey) {
                $tplRaw = trim((string) ($rawRow[$tplKey] ?? ''));
                $tplRes = (string) ($resRow[$tplKey] ?? $tplRaw);
                if ($tplRaw !== '') {
                    $targetRel = $resolvePathCandidate($tplRes, $docRoot);
                    if ($targetRel !== null) {
                        $addRef($targetRel, [
                            'sourceType' => 'table_content',
                            'sourcePath' => $tableRel ?? 'conf/mghtable.json',
                            'contentid' => $pid,
                            'groupid' => $gid,
                            'caption' => $caption,
                            'rowIndex' => $idx,
                            'key' => $tplKey,
                            'raw' => $tplRaw,
                        ]);
                    }
                }
            }

            $rawContentsMap = isset($rawRow['contents']) && is_array($rawRow['contents']) ? $rawRow['contents'] : [];
            $resContentsMap = isset($resRow['contents']) && is_array($resRow['contents']) ? $resRow['contents'] : [];
            foreach ($rawContentsMap as $cid => $cEntry) {
                if (!is_array($cEntry)) {
                    continue;
                }
                $resEntry = isset($resContentsMap[$cid]) && is_array($resContentsMap[$cid]) ? $resContentsMap[$cid] : $cEntry;
                foreach ($cEntry as $key => $val) {
                    if (in_array($key, $knownMeta, true) || !is_string($val) || trim($val) === '') {
                        continue;
                    }
                    $resolvedVal = (string) ($resEntry[$key] ?? $val);
                    $isRefKey = (bool) preg_match('~^(?:content|banner)\d*$~i', (string) $key)
                        || (bool) preg_match('~\.html?$~i', $resolvedVal);
                    if (!$isRefKey) {
                        continue;
                    }
                    $targetRel = $resolvePathCandidate($resolvedVal, $docRoot);
                    if ($targetRel !== null) {
                        $addRef($targetRel, [
                            'sourceType' => 'table_content',
                            'sourcePath' => $tableRel ?? 'conf/mghtable.json',
                            'contentid' => $pid,
                            'groupid' => $gid,
                            'caption' => (string) ($cEntry['caption'] ?? $caption),
                            'rowIndex' => $idx,
                            'key' => "$cid.$key",
                            'raw' => $val,
                        ]);
                    }
                }
            }
        }

        // 3 & 4. HTML / CSS / JS ファイルからの参照を静的解析
        foreach ($existingFilesMap as $actualRel) {
            $fileType = self::classifyFileType($actualRel);
            if (!in_array($fileType, ['html', 'css', 'js'], true)) {
                continue;
            }
            $full = $siteRoot . '/' . $actualRel;
            $size = @filesize($full);
            if ($size === false || $size === 0 || $size > 2 * 1024 * 1024) {
                continue;
            }
            $text = @file_get_contents($full);
            if ($text === false || $text === '') {
                continue;
            }
            $baseDir = dirname($full);
            $lines = preg_split('~\r\n|\r|\n~', $text) ?: [];

            if ($fileType === 'html') {
                foreach ($lines as $lineIdx => $lineText) {
                    $lineNo = $lineIdx + 1;
                    // mgh コメントタグ参照 (mgh:IMPORT type="body|title" src, mgh:BANNER src/file)
                    if (preg_match_all('~<!--\s*mgh:(IMPORT|BANNER)\b(.*?)-->~i', $lineText, $mghMatches, PREG_SET_ORDER)) {
                        foreach ($mghMatches as $m) {
                            $tagName = strtoupper($m[1]);
                            $opts = \MergeHtml\Core\tagOptions($m[2]);
                            if ($tagName === 'IMPORT') {
                                $impType = strtolower(trim((string) ($opts['type'] ?? '')));
                                $pairs = ($impType === 'body' || $impType === 'title')
                                    ? [["mgh:IMPORT $impType", trim((string) ($opts['src'] ?? ''))]]
                                    : [];
                            } else {
                                $pairs = [['mgh:BANNER src', $opts['src'] ?? ($opts['file'] ?? '')]];
                            }
                            foreach ($pairs as [$kindLabel, $rawRef]) {
                                if ($rawRef === '') {
                                    continue;
                                }
                                $target = $resolvePathCandidate($rawRef, $docRoot);
                                if ($target !== null) {
                                    $addRef($target, [
                                        'sourceType' => 'html',
                                        'sourcePath' => $actualRel,
                                        'line' => $lineNo,
                                        'kind' => $kindLabel,
                                        'raw' => $rawRef,
                                    ]);
                                }
                            }
                        }
                    }
                    // HTML 属性参照 (href / src / background / poster / data)
                    if (preg_match_all('~\b(href|src|background|poster|data)\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'=<>`]+))~i', $lineText, $attrMatches, PREG_SET_ORDER)) {
                        foreach ($attrMatches as $m) {
                            $attrName = strtolower($m[1]);
                            $rawRef = ($m[2] ?? '') !== '' ? $m[2] : (($m[3] ?? '') !== '' ? $m[3] : ($m[4] ?? ''));
                            if ($rawRef === '') {
                                continue;
                            }
                            $target = $resolvePathCandidate($rawRef, $baseDir);
                            if ($target !== null) {
                                $addRef($target, [
                                    'sourceType' => 'html',
                                    'sourcePath' => $actualRel,
                                    'line' => $lineNo,
                                    'kind' => $attrName,
                                    'raw' => $rawRef,
                                ]);
                            }
                        }
                    }
                    // インライン CSS url(...)
                    if (preg_match_all('~url\(\s*(?:"([^"]*)"|\'([^\']*)\'|([^)\s]+))\s*\)~i', $lineText, $urlMatches, PREG_SET_ORDER)) {
                        foreach ($urlMatches as $m) {
                            $rawRef = ($m[1] ?? '') !== '' ? $m[1] : (($m[2] ?? '') !== '' ? $m[2] : ($m[3] ?? ''));
                            if ($rawRef === '') {
                                continue;
                            }
                            $target = $resolvePathCandidate($rawRef, $baseDir);
                            if ($target !== null) {
                                $addRef($target, [
                                    'sourceType' => 'html',
                                    'sourcePath' => $actualRel,
                                    'line' => $lineNo,
                                    'kind' => 'url()',
                                    'raw' => $rawRef,
                                ]);
                            }
                        }
                    }
                    // stylesw.cgi?id=1 によるテンプレート style.css 参照
                    if (preg_match('~stylesw\.cgi\?id=1~i', $lineText)) {
                        $tplCss = canonicalPath(absolutePath($docRoot, (string) ($resolvedCfg['template'] ?? '') . '/style.css'));
                        $tplCssRel = $toSiteRel($tplCss);
                        if ($tplCssRel !== null) {
                            $addRef($tplCssRel, [
                                'sourceType' => 'html',
                                'sourcePath' => $actualRel,
                                'line' => $lineNo,
                                'kind' => 'stylesw',
                                'raw' => 'stylesw.cgi?id=1',
                            ]);
                        }
                    }
                }
            } elseif ($fileType === 'css') {
                foreach ($lines as $lineIdx => $lineText) {
                    $lineNo = $lineIdx + 1;
                    if (preg_match_all('~url\(\s*(?:"([^"]*)"|\'([^\']*)\'|([^)\s]+))\s*\)~i', $lineText, $urlMatches, PREG_SET_ORDER)) {
                        foreach ($urlMatches as $m) {
                            $rawRef = ($m[1] ?? '') !== '' ? $m[1] : (($m[2] ?? '') !== '' ? $m[2] : ($m[3] ?? ''));
                            if ($rawRef === '') {
                                continue;
                            }
                            $target = $resolvePathCandidate($rawRef, $baseDir) ?? $resolvePathCandidate($rawRef, $docRoot);
                            if ($target !== null) {
                                $addRef($target, [
                                    'sourceType' => 'css',
                                    'sourcePath' => $actualRel,
                                    'line' => $lineNo,
                                    'kind' => 'url()',
                                    'raw' => $rawRef,
                                ]);
                            }
                        }
                    }
                    if (preg_match_all('~@import\s+(?:"([^"]+)"|\'([^\']+)\')~i', $lineText, $impMatches, PREG_SET_ORDER)) {
                        foreach ($impMatches as $m) {
                            $rawRef = ($m[1] ?? '') !== '' ? $m[1] : ($m[2] ?? '');
                            if ($rawRef === '') {
                                continue;
                            }
                            $target = $resolvePathCandidate($rawRef, $baseDir) ?? $resolvePathCandidate($rawRef, $docRoot);
                            if ($target !== null) {
                                $addRef($target, [
                                    'sourceType' => 'css',
                                    'sourcePath' => $actualRel,
                                    'line' => $lineNo,
                                    'kind' => '@import',
                                    'raw' => $rawRef,
                                ]);
                            }
                        }
                    }
                }
            } elseif ($fileType === 'js') {
                foreach ($lines as $lineIdx => $lineText) {
                    $lineNo = $lineIdx + 1;
                    if (preg_match_all('~(["\'])([^"\'\r\n]{3,200}\.(?:png|jpe?g|gif|svg|webp|avif|bmp|ico|css|js|html?|json))\1~i', $lineText, $jsMatches, PREG_SET_ORDER)) {
                        foreach ($jsMatches as $m) {
                            $rawRef = $m[2];
                            $target = $resolvePathCandidate($rawRef, $baseDir);
                            if ($target !== null) {
                                $addRef($target, [
                                    'sourceType' => 'js',
                                    'sourcePath' => $actualRel,
                                    'line' => $lineNo,
                                    'kind' => 'script',
                                    'raw' => $rawRef,
                                ]);
                            }
                        }
                    }
                }
            }
        }

        return $refs;
    }

    private static function classifyFolderKind(string $relPath): string
    {
        $top = strtolower(explode('/', ltrim(str_replace('\\', '/', $relPath), '/'), 2)[0]);
        return match ($top) {
            'conf' => 'conf',
            'contents' => 'contents',
            'runtime' => 'runtime',
            'template' => 'template',
            default => 'other',
        };
    }

    private static function classifyFileType(string $relPath): string
    {
        $ext = strtolower(pathinfo($relPath, PATHINFO_EXTENSION));
        return match ($ext) {
            'html', 'htm' => 'html',
            'css' => 'css',
            'png', 'jpg', 'jpeg', 'gif', 'svg', 'webp', 'avif', 'bmp', 'ico' => 'image',
            'log' => 'log',
            'js', 'mjs' => 'js',
            'json' => 'json',
            'dat', 'lock' => 'data',
            'txt', 'md', 'csv', 'xml' => 'text',
            default => 'other',
        };
    }

    private function isEditableSiteFile(string $relPath): bool
    {
        $top = strtolower(explode('/', ltrim(str_replace('\\', '/', $relPath), '/'), 2)[0]);
        if (!in_array($top, ['template', 'contents'], true)) {
            return false;
        }
        return in_array(self::classifyFileType($relPath), ['html', 'css', 'js', 'text', 'json'], true);
    }

    private function resolveFileViewMode(string $relPath): string
    {
        $fileType = self::classifyFileType($relPath);
        if ($fileType === 'image') {
            return 'image';
        }
        if ($this->isEditableSiteFile($relPath)) {
            return $fileType === 'html' ? 'asset' : 'asset-source';
        }
        if (in_array($fileType, ['html', 'css', 'js', 'json', 'log', 'data', 'text'], true)) {
            return 'text-readonly';
        }
        return 'binary';
    }

    private function isProtectedSiteFile(string $relPath): bool
    {
        $norm = strtolower($this->normalizeSiteRelativePath($relPath));
        if (in_array($norm, ['conf/mghsite.json', 'conf/mghconfig.json', 'conf/mghtable.json'], true)) {
            return true;
        }
        try {
            $all = $this->loadAll();
            $siteRoot = rtrim(canonicalPath($this->siteDir), '/') . '/';
            foreach ([$this->configPath, $all['tablePath']] as $protectedAbs) {
                $pNorm = canonicalPath($protectedAbs);
                if (str_starts_with(strtolower($pNorm), strtolower($siteRoot))) {
                    $rel = strtolower(substr($pNorm, strlen($siteRoot)));
                    if ($rel === $norm) {
                        return true;
                    }
                }
            }
        } catch (\Throwable) {
        }
        return false;
    }

    private function normalizeSiteRelativePath(string $relPath): string
    {
        $rel = str_replace('\\', '/', trim($relPath));
        while (str_starts_with($rel, './')) {
            $rel = substr($rel, 2);
        }
        return ltrim($rel, '/');
    }

    private function assertSiteFilePath(string $relPath, bool $mustExist): string
    {
        $raw = str_replace('\\', '/', trim($relPath));
        if ($raw === '' || preg_match('~[\x00-\x1f]~', $raw) || str_starts_with($raw, '/') || preg_match('~^[a-zA-Z]:~', $raw)) {
            throw new InvalidArgumentException("不正なファイルパスです: $relPath");
        }
        $normalized = $this->normalizeSiteRelativePath($raw);
        if ($normalized === '') {
            throw new InvalidArgumentException("不正なファイルパスです: $relPath");
        }
        $parts = explode('/', $normalized);
        foreach ($parts as $part) {
            if ($part === '' || $part === '.' || $part === '..' || preg_match('~[*?"<>|:]~', $part) || rtrim($part, ' .') !== $part) {
                throw new InvalidArgumentException("許可されないパス要素が含まれています: $relPath");
            }
            $stem = strtoupper(explode('.', $part, 2)[0]);
            if (in_array($stem, self::WINDOWS_RESERVED, true)) {
                throw new InvalidArgumentException("予約されたファイル名は使用できません: $part");
            }
        }
        $root = rtrim(canonicalPath($this->siteDir), '/');
        $full = normalizePath($root . '/' . $normalized);
        if (!pathWithin($full, $root)) {
            throw new InvalidArgumentException("サイトディレクトリ外へのアクセスは禁止されています: $relPath");
        }
        $check = $root;
        foreach ($parts as $part) {
            $check .= '/' . $part;
            if (is_link($check)) {
                throw new InvalidArgumentException("シンボリックリンク経由のアクセスは禁止されています: $relPath");
            }
        }
        if ($mustExist && !file_exists($full)) {
            throw new InvalidArgumentException("ファイルが見つかりません: $normalized");
        }
        return $full;
    }

    private static function buildFileTemplateContent(string $templateKind, string $title): string
    {
        $safeTitle = htmlspecialchars($title !== '' ? $title : '新規ファイル', ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');
        return match ($templateKind) {
            'html_template' => <<<HTML
<!DOCTYPE html>
<html lang="ja">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>{$safeTitle}</title>
</head>
<body>
  <header>
    <h1><!-- mgh:CONTENT type="value" key="caption" --></h1>
  </header>
  <main>
    <!-- mgh:CONTENT type="body" key="content1" -->
  </main>
  <footer>
    <p>最終更新: <!-- mgh:CONTENT type="value" key="lastupd" --></p>
  </footer>
</body>
</html>

HTML,
            'html_banner' => <<<HTML
<!DOCTYPE html>
<html lang="ja">
<head>
  <meta charset="utf-8">
  <title>{$safeTitle}</title>
</head>
<body>
<!-- mgh-st:BANNER -->
<div>サンプルバナー A</div>
<br>
<div>サンプルバナー B</div>
<!-- mgh-ed:BANNER -->
</body>
</html>

HTML,
            'css' => <<<CSS
@charset "utf-8";

/* {$title} */
:root {
  --accent-color: #2563eb;
}

body {
  margin: 0;
  padding: 0;
  font-family: system-ui, -apple-system, "Segoe UI", sans-serif;
}

CSS,
            'js' => <<<JS
(() => {
  'use strict';

  // {$title}
  document.addEventListener('DOMContentLoaded', () => {
    // 初期化処理をここに記述します
  });
})();

JS,
            default => <<<HTML
<!DOCTYPE html>
<html lang="ja">
<head>
  <meta charset="utf-8">
  <title>{$safeTitle}</title>
</head>
<body>
  <h2>{$safeTitle}</h2>
  <p>ここに本文を記述します。</p>
</body>
</html>

HTML,
        };
    }

    /**
     * 個別 HTML 素材（テンプレート・コンテント・バナー）を読み込む。
     */
    public function readAsset(string $relPath): array
    {
        $all = $this->loadAll();
        $docRoot = $all['resolvedConfig']['docRoot'];
        $full = $this->assertEditableAssetPath($docRoot, $relPath, mustExist: false);
        $normalizedRel = ltrim(str_replace('\\', '/', $relPath), './');
        $exists = is_file($full);
        $content = $exists ? readUtf8($full) : '';
        $ext = strtolower(pathinfo($normalizedRel, PATHINFO_EXTENSION));
        $docTypeRule = (string) ($all['resolvedConfig']['docTypeRule'] ?? '');
        $docTypeWarning = null;
        if ($exists && $docTypeRule !== '' && in_array($ext, ['html', 'htm'], true) && str_starts_with($normalizedRel, 'contents/')) {
            $firstLine = rtrim(strtok($content, "\r\n") ?: '', "\r\n");
            $pattern = '~' . str_replace('~', '\~', $docTypeRule) . '~';
            if (@preg_match($pattern, $firstLine) !== 1) {
                $docTypeWarning = "先頭行が docTypeRule ($docTypeRule) に一致しません。";
            }
        }
        $kind = match (true) {
            $ext === 'css' => 'css',
            $ext === 'js' || $ext === 'mjs' => 'js',
            str_starts_with($normalizedRel, 'template/') => 'template',
            preg_match('~<!--\s*mgh-st:BANNER\s*-->~i', $content) === 1 || str_contains(strtolower($normalizedRel), 'banner') => 'banner',
            default => 'content',
        };

        return [
            'path' => $normalizedRel,
            'exists' => $exists,
            'kind' => $kind,
            'content' => $content,
            'docTypeWarning' => $docTypeWarning,
            'mtime' => $exists ? (filemtime($full) ?: 0) : 0,
        ];
    }

    /**
     * 個別 HTML 素材を保存（または新規作成）する。
     */
    public function writeAsset(string $relPath, string $content, bool $createOnly = false): array
    {
        $all = $this->loadAll();
        $docRoot = $all['resolvedConfig']['docRoot'];
        $full = $this->assertEditableAssetPath($docRoot, $relPath, mustExist: false);
        if ($createOnly && is_file($full)) {
            throw new InvalidArgumentException("ファイルは既に存在します: $relPath");
        }
        if (!preg_match('//u', $content)) {
            throw new InvalidArgumentException('UTF-8 として有効なテキストを指定してください。');
        }
        $dir = dirname($full);
        if (!is_dir($dir) && !mkdir($dir, 0777, true) && !is_dir($dir)) {
            throw new RuntimeException("親ディレクトリを作成できません: $dir");
        }
        $tmp = $full . '.tmp.' . bin2hex(random_bytes(4));
        file_put_contents($tmp, $content);
        if (!@rename($tmp, $full)) {
            @unlink($full);
            if (!rename($tmp, $full)) {
                @unlink($tmp);
                throw new RuntimeException("ファイルを保存できませんでした: $relPath");
            }
        }

        return [
            'asset' => $this->readAsset($relPath),
            'check' => $this->runCheck(),
        ];
    }

    /**
     * 既存 mghcore で結合ページ HTML を生成する。
     * 通常プレビュー時はサイト内の runtime/data/（アクセスカウンタ・バナーカウンタ・アクセスログ・ランキング）を更新する。
     *
     * @param array<string, string> $cookies 受信 Cookie
     * @param list<array{string, string, int}> $responseCookies 応答 Set-Cookie 出力先
     */
    public function renderMergedPage(
        string $contentId,
        string $previewOrigin,
        bool $rawHtml = false,
        array $cookies = [],
        array &$responseCookies = [],
        ?string $studioOrigin = null,
        string $device = 'pc',
    ): string {
        $all = $this->loadAll();
        $config = $all['resolvedConfig'];
        $tables = $all['resolvedTable'];

        // プレビュー専用 URL に合わせて webRoot と topPage を一時差し替え（実ファイルは変更しない）
        $previewBase = rtrim($previewOrigin, '/') . '/preview';
        $config['webRoot'] = $previewBase;
        $config['topPage'] = $previewBase . '/top';

        $context = new MergeContext(
            $config,
            $tables,
            $contentId,
            local: false,
            address: '127.0.0.1',
            cookies: $cookies,
            writeState: !$rawHtml && (bool) ($config['writeState'] ?? true),
            device: $device,
        );
        $html = $context->mergeHtml();
        $responseCookies = $context->responseCookies;

        // 旧 CSS 切替リンク（stylesw.cgi）をローカルプレビューの stylesw へ変換
        $styleswUrl = $context->assetUrl('stylesw');
        $html = preg_replace('~(["\'])(?:https?://[^"\']*/|\.\.?/|\./)?stylesw\.cgi(\?[^"\']*)?(["\'])~i', '$1' . $styleswUrl . '$2$3', $html) ?? $html;

        // サイト側でファビコン未設定時は Merge HTML メインロゴをファビコンとして補完
        $html = injectDefaultFavicon($html, $context->assetUrl('favicon.svg'), $config['docRoot']);

        if ($rawHtml) {
            return $html;
        }

        return $this->injectPreviewBridge($html, $studioOrigin);
    }

    /**
     * プレビュー用のサイト内検索結果ページ HTML を生成する。
     */
    public function renderSearchPage(string $query, string $previewOrigin, ?string $studioOrigin = null): string
    {
        $all = $this->loadAll();
        $config = $all['resolvedConfig'];
        $tables = $all['resolvedTable'];

        $previewBase = rtrim($previewOrigin, '/') . '/preview';
        $config['webRoot'] = $previewBase;
        $config['topPage'] = $previewBase . '/top';

        $context = new MergeContext($config, $tables, '', local: false, address: '127.0.0.1', writeState: false);
        $html = coreRenderSearchPage($context, $query);
        $html = injectDefaultFavicon($html, './favicon.svg', $config['docRoot']);
        return $this->injectPreviewBridge($html, $studioOrigin);
    }

    /**
     * プレビュー iframe 内のメニュー遷移（menu.js の setLocation / target="_top" / <a> リンク）を
     * すべて親 GUI のプレビュー切替・ツリー連動へ変換し、親ウィンドウ（mghstudio）の上書きを防ぐ。
     */
    private function injectPreviewBridge(string $html, ?string $studioOrigin = null): string
    {
        $targetOriginJs = json_encode($studioOrigin !== null && $studioOrigin !== '' ? $studioOrigin : '', JSON_HEX_TAG | JSON_UNESCAPED_SLASHES);
        $bridgeScript = <<<HTML
<script data-mghstudio-bridge="1">
(function () {
  var studioOrigin = {$targetOriginJs} || window.location.origin;
  function postToStudio(msg) {
    if (window.parent && window.parent !== window) {
      window.parent.postMessage(msg, studioOrigin);
    }
  }
  function notifyMeta() {
    postToStudio({ type: 'mghstudio:meta', scope: 'page', title: document.title || '' });
  }
  document.addEventListener('DOMContentLoaded', notifyMeta);
  window.addEventListener('load', notifyMeta);

  function navigateInStudio(href, target) {
    if (!href) return false;
    try {
      var u = new URL(href, window.location.href);
      if (u.origin === window.location.origin) {
        var cid = null;
        if (u.pathname.endsWith('/preview/mgh')) {
          cid = u.searchParams.get('contentid');
        } else {
          var m = u.pathname.match(/\/preview\/([^/]+)(?:\/([^/]+))?$/);
          if (m) {
            var seg = decodeURIComponent(m[1]);
            var sub = m[2] ? decodeURIComponent(m[2]) : '';
            if (['mgh', 'search', 'stylesw', 'raw', 'contents', 'template', 'mghform.js', 'mghmenu.js', 'mghmenu.css', 'mghsearch.css', 'mghselector.css', 'mghselector.js', 'favicon.svg', 'favicon.ico', 'favicon.png'].indexOf(seg) === -1) {
              cid = sub ? (seg + '/' + sub) : seg;
            }
          }
        }
        if (cid !== null && window.parent && window.parent !== window) {
          postToStudio({ type: 'mghstudio:navigate', contentid: cid });
          return true;
        }
      }
      if (target === '_top' || target === '_parent') {
        if (u.origin === window.location.origin) {
          window.location.href = u.href;
        } else {
          window.open(u.href, '_blank', 'noopener');
        }
        return true;
      }
    } catch (_) {}
    return false;
  }

  function rewriteTargets(root) {
    if (!root || !root.querySelectorAll) return;
    root.querySelectorAll('a[target], form[target], area[target]').forEach(function (el) {
      var t = (el.getAttribute('target') || '').toLowerCase();
      if (t === '_top' || t === '_parent') {
        el.setAttribute('target', '_self');
      }
    });
  }

  rewriteTargets(document);
  document.addEventListener('DOMContentLoaded', function () { rewriteTargets(document); });

  // menu.js の setLocation(url, target) を安全なプレビュー内遷移へ差し替え
  var origSetLocation = typeof window.setLocation === 'function' ? window.setLocation : null;
  window.setLocation = function (url, target) {
    var t = (target || '').toLowerCase();
    if (navigateInStudio(url, t || '_self')) {
      return;
    }
    if (t === '_blank') {
      window.open(url, '_blank', 'noopener');
      return;
    }
    if (origSetLocation && t !== '_top' && t !== '_parent') {
      origSetLocation(url, target);
      return;
    }
    window.location.href = url;
  };

  var origOpen = window.open;
  window.open = function (url, target, features) {
    var t = (target || '').toLowerCase();
    if ((t === '_top' || t === '_parent' || t === '_self' || t === '') && navigateInStudio(url, t || '_self')) {
      return window;
    }
    return origOpen.call(window, url, t === '_top' || t === '_parent' ? '_blank' : target, features);
  };

  document.addEventListener('click', function (ev) {
    var a = ev.target && ev.target.closest ? ev.target.closest('a[href]') : null;
    if (!a) return;
    var href = a.getAttribute('href') || '';
    var target = (a.getAttribute('target') || '').toLowerCase();
    if (navigateInStudio(href, target)) {
      ev.preventDefault();
    }
  }, true);
})();
</script>
HTML;

        if (preg_match('~</body>~i', $html)) {
            return preg_replace('~</body>~i', $bridgeScript . "\n</body>", $html, 1) ?? ($html . $bridgeScript);
        }
        return $html . "\n" . $bridgeScript;
    }

    /**
     * ローカルプレビュー用の CSS 切替（stylesw 互換）。
     */
    public function renderStylesw(string $id, string $userAgent): string
    {
        if ($id !== '1') {
            return '';
        }
        $all = $this->loadAll();
        $docRoot = rtrim($all['resolvedConfig']['docRoot'], '/');
        $candidates = [
            $docRoot . '/template/surasura/style.css',
            canonicalPath(absolutePath($docRoot, (string) ($all['resolvedConfig']['template'] ?? '') . '/style.css')),
        ];
        $file = null;
        foreach ($candidates as $cand) {
            if (is_file($cand) && pathWithin($cand, $docRoot)) {
                $file = $cand;
                break;
            }
        }
        if ($file === null) {
            return '';
        }
        $browser = str_contains($userAgent, 'MSIE') ? 'IE' : (str_contains($userAgent, 'Mozilla') ? 'MF' : '');
        $lines = preg_split('~(?<=\n)~', readUtf8($file), -1, PREG_SPLIT_NO_EMPTY);
        $css = '';
        foreach ($lines as $line) {
            if (!preg_match('~#(IE|MF)(.*)~i', $line, $match)) {
                $css .= $line;
            } elseif (strtoupper($match[1]) === $browser) {
                $css .= $match[2];
            }
        }
        return $css;
    }

    /**
     * 個別 HTML（テンプレート・コンテント・バナー）の単体プレビュー HTML を生成する。
     */
    public function renderRawAssetPreview(string $relPath, bool $showMghMarkers = true, ?string $studioOrigin = null): string
    {
        $asset = $this->readAsset($relPath);
        if (!$asset['exists']) {
            $escaped = htmlspecialchars($asset['path'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            return "<!DOCTYPE html><html lang=\"ja\"><head><meta charset=\"utf-8\"></head><body style=\"font-family:sans-serif;padding:24px;color:#b91c1c;\"><h3>ファイルが見つかりません</h3><p><code>$escaped</code> は存在しません。「ソース編集」または新規作成から作成できます。</p></body></html>";
        }

        $baseDir = dirname($asset['path']);
        $baseHref = '/preview/' . ($baseDir === '.' ? '' : trim($baseDir, '/') . '/');
        $content = $asset['content'];

        // バナーファイル（mgh-st:BANNER〜mgh-ed:BANNER）は各バナーをカード表示
        if ($asset['kind'] === 'banner' && preg_match('~<!--\s*mgh-st:BANNER\s*-->(.*?)<!--\s*mgh-ed:BANNER\s*-->~is', $content, $m)) {
            $inner = trim($m[1]);
            $parts = preg_split('~^\s*<br\s*/?>\s*$~im', $inner) ?: [];
            $cards = '';
            $num = 0;
            foreach ($parts as $part) {
                $part = trim($part);
                if ($part === '') {
                    continue;
                }
                ++$num;
                $cards .= "<section style=\"margin:12px 0;padding:12px;border:1px dashed #94a3b8;border-radius:8px;background:#fff;\"><div style=\"font-size:12px;color:#475569;margin-bottom:8px;\">バナー #$num</div><div>$part</div></section>";
            }
            $escapedPath = htmlspecialchars($asset['path'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            return "<!DOCTYPE html><html lang=\"ja\"><head><meta charset=\"utf-8\"><base href=\"$baseHref\"><style>body{font-family:sans-serif;background:#f8fafc;margin:0;padding:16px;color:#1e293b;}</style></head><body><div style=\"font-size:13px;color:#334155;margin-bottom:8px;\">ローテーションバナー一覧プレビュー: <code>$escapedPath</code> ($num 件)</div>$cards</body></html>";
        }

        // テンプレート選択時：mgh 置換タグと mgh-st/mgh-ed 範囲マーカーを別色の視覚的バッジへ展開（任意）
        // mgh:IMPORT（type="body|title" src）と mgh:BANNER（src/file）はクリックで対象ファイルを開けるリンクバッジにする
        $hasAssetLinks = false;
        if ($asset['kind'] === 'template' && $showMghMarkers) {
            $allForMarkers = $this->loadAll();
            $docRootForMarkers = rtrim($allForMarkers['resolvedConfig']['docRoot'], '/');
            $content = preg_replace_callback('~<!--\s*((mgh-st|mgh-ed|mgh):[^>-]+(?:-[^-]+)*?)\s*-->~i', function (array $match) use ($docRootForMarkers, &$hasAssetLinks): string {
                $prefix = strtolower($match[2]);
                $rawInner = trim($match[1]);
                $label = htmlspecialchars($rawInner, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                if ($prefix === 'mgh-st' || $prefix === 'mgh-ed') {
                    return "<span style=\"display:inline-block;padding:2px 6px;margin:2px;font-family:monospace;font-size:12px;background:#e2e8f0;color:#334155;border:1px solid #94a3b8;border-radius:4px;\">$label</span>";
                }
                if (preg_match('~^mgh:(IMPORT|BANNER)\b(.*)$~i', $rawInner, $tagMatch)) {
                    $tagKind = strtoupper($tagMatch[1]);
                    $opts = \MergeHtml\Core\tagOptions($tagMatch[2]);
                    if ($tagKind === 'IMPORT') {
                        $impType = strtolower(trim((string) ($opts['type'] ?? '')));
                        $rawRef = ($impType === 'body' || $impType === 'title')
                            ? trim((string) ($opts['src'] ?? ''))
                            : '';
                    } else {
                        $rawRef = trim((string) ($opts['src'] ?? ($opts['file'] ?? '')));
                    }
                    if ($rawRef !== '') {
                        $safeFull = $this->safeDocRootPath($docRootForMarkers, $rawRef);
                        if ($safeFull !== null) {
                            $relTarget = ltrim($this->toDocRelativePath($docRootForMarkers, $rawRef), './');
                            if (str_starts_with($relTarget, 'template/') || str_starts_with($relTarget, 'contents/')) {
                                $hasAssetLinks = true;
                                $escapedTarget = htmlspecialchars($relTarget, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                                $exists = is_file($safeFull);
                                $bg = $exists ? '#eff6ff' : '#fef2f2';
                                $fg = $exists ? '#1d4ed8' : '#b91c1c';
                                $bd = $exists ? '#3b82f6' : '#ef4444';
                                return "<a href=\"#\" data-mghstudio-open-asset=\"$escapedTarget\" title=\"$escapedTarget\" style=\"display:inline-flex;align-items:center;gap:4px;padding:2px 7px;margin:2px;font-family:monospace;font-size:12px;background:$bg;color:$fg;border:1px solid $bd;border-radius:4px;text-decoration:underline;cursor:pointer;\">$label &#8599;</a>";
                            }
                        }
                    }
                }
                return "<span style=\"display:inline-block;padding:2px 6px;margin:2px;font-family:monospace;font-size:12px;background:#fef3c7;color:#92400e;border:1px solid #f59e0b;border-radius:4px;\">$label</span>";
            }, $content) ?? $content;
        }

        // 旧 stylesw.cgi リンク補正
        $content = preg_replace('~(["\'])(?:https?://[^"\']*/|\.\.?/|\./)?stylesw\.cgi(\?[^"\']*)?(["\'])~i', '$1/preview/stylesw$2$3', $content) ?? $content;

        // コンテント単体プレビュー時：テンプレート側で読み込まれる imgview 等を補完し、
        // マージ後ルート基準（./contents/...）のスクリプト内パスを /preview/... へ補正する。
        $extraHead = '';
        if ($asset['kind'] === 'content') {
            $content = preg_replace_callback('~<script\b[^>]*>.*?</script>~is', static function (array $m): string {
                return preg_replace('~(["\'])\./(contents|template)/~i', '$1/preview/$2/', $m[0]) ?? $m[0];
            }, $content) ?? $content;

            $all = $this->loadAll();
            $docRoot = rtrim($all['resolvedConfig']['docRoot'], '/');
            if (preg_match('~\b(?:setImageView|showImageView)\s*\(~', $content)
                && !preg_match('~imgview\.js~i', $content)
                && is_file($docRoot . '/template/imgview/imgview.js')
            ) {
                if (is_file($docRoot . '/template/imgview/imgview.css')) {
                    $extraHead .= "\n<link rel=\"stylesheet\" href=\"/preview/template/imgview/imgview.css\">";
                }
                $extraHead .= "\n<script src=\"/preview/template/imgview/imgview.js\"></script>";
                if (!preg_match('~\bid\s*=\s*["\']?imgview["\']?\b~i', $content)) {
                    $imgviewDiv = '<div id="imgview" class="imgview"></div>';
                    $content = preg_match('~</body>~i', $content)
                        ? (preg_replace('~</body>~i', $imgviewDiv . "\n</body>", $content, 1) ?? ($content . $imgviewDiv))
                        : ($content . "\n" . $imgviewDiv);
                }
            }
        }

        $targetOriginJs = json_encode($studioOrigin !== null && $studioOrigin !== '' ? $studioOrigin : '', JSON_HEX_TAG | JSON_UNESCAPED_SLASHES);
        $assetBridge = <<<HTML
<script data-mghstudio-asset-bridge="1">
(function () {
  var studioOrigin = {$targetOriginJs} || window.location.origin;
  function postToStudio(msg) {
    if (window.parent && window.parent !== window) {
      window.parent.postMessage(msg, studioOrigin);
    }
  }
  function measureContentWidth() {
    if (!document.body) return 0;
    var cw = Math.max(document.documentElement ? document.documentElement.scrollWidth : 0, document.body.scrollWidth || 0);
    var scrollX = window.scrollX || 0;
    var elems = document.body.querySelectorAll('*');
    var limit = Math.min(elems.length, 400);
    for (var i = 0; i < limit; i++) {
      var rect = elems[i].getBoundingClientRect();
      if (rect.width > 0 && rect.height > 0) {
        var rightEdge = Math.ceil(rect.right + scrollX);
        if (rightEdge > cw) cw = rightEdge;
      }
    }
    return cw;
  }
  function notifyMeta() {
    postToStudio({ type: 'mghstudio:meta', scope: 'asset', title: document.title || '', contentWidth: measureContentWidth() });
  }
  document.addEventListener('DOMContentLoaded', notifyMeta);
  window.addEventListener('load', function () {
    notifyMeta();
    setTimeout(notifyMeta, 250);
  });
  window.addEventListener('scroll', function () {
    var scroller = document.scrollingElement || document.documentElement || document.body;
    if (!scroller) return;
    var max = scroller.scrollHeight - window.innerHeight;
    if (max <= 0) return;
    postToStudio({ type: 'mghstudio:scroll', ratio: Math.min(1, Math.max(0, scroller.scrollTop / max)) });
  }, { passive: true });
  window.addEventListener('message', function (ev) {
    if (ev.origin !== studioOrigin || !ev.data) return;
    if (ev.data.type === 'mghstudio:scrollTo' && typeof ev.data.ratio === 'number') {
      var scroller = document.scrollingElement || document.documentElement || document.body;
      if (!scroller) return;
      var max = scroller.scrollHeight - window.innerHeight;
      if (max > 0) {
        window.scrollTo(window.scrollX || 0, Math.round(Math.min(1, Math.max(0, ev.data.ratio)) * max));
      }
    } else if (ev.data.type === 'mghstudio:measure') {
      notifyMeta();
    }
  });
  document.addEventListener('click', function (ev) {
    var a = ev.target && ev.target.closest ? ev.target.closest('a[data-mghstudio-open-asset]') : null;
    if (!a) return;
    ev.preventDefault();
    var target = a.getAttribute('data-mghstudio-open-asset') || '';
    if (target) {
      postToStudio({ type: 'mghstudio:openAsset', path: target });
    }
  }, true);
})();
</script>
HTML;
        $content = preg_match('~</body>~i', $content)
            ? (preg_replace('~</body>~i', $assetBridge . "\n</body>", $content, 1) ?? ($content . $assetBridge))
            : ($content . "\n" . $assetBridge);

        // 相対パス解決用 <base> 挿入
        $baseTag = '<base href="' . htmlspecialchars($baseHref, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '">' . $extraHead;
        if (preg_match('~<head[^>]*>~i', $content)) {
            return preg_replace('~(<head[^>]*>)~i', '$1' . "\n" . $baseTag, $content, 1) ?? ($baseTag . $content);
        }
        return "<!DOCTYPE html><html lang=\"ja\"><head><meta charset=\"utf-8\">$baseTag</head><body>$content</body></html>";
    }

    /**
     * プレビュー用のファビコンを返す（サイト独自の favicon.ico があれば優先、未配置なら Merge HTML メインロゴ）。
     *
     * @return array{bytes: string, mime: string}|null
     */
    public function resolvePreviewFavicon(): ?array
    {
        $all = $this->loadAll();
        $docRoot = rtrim($all['resolvedConfig']['docRoot'], '/');
        foreach (['favicon.ico' => 'image/vnd.microsoft.icon', 'favicon.svg' => 'image/svg+xml; charset=utf-8', 'favicon.png' => 'image/png'] as $name => $mime) {
            $path = "$docRoot/$name";
            if (is_file($path) && !is_link($path)) {
                $bytes = @file_get_contents($path);
                if ($bytes !== false) {
                    return ['bytes' => $bytes, 'mime' => $mime];
                }
            }
        }
        $logo = defaultLogoSvgPath();
        if (!is_file($logo)) {
            return null;
        }
        return ['bytes' => readUtf8($logo), 'mime' => 'image/svg+xml; charset=utf-8'];
    }

    /**
     * プレビュー用の静的素材ファイルパスを安全に解決する。
     *
     * @return array{path: string, mime: string}|null
     */
    public function resolvePreviewStaticAsset(string $area, string $relPath): ?array
    {
        if (!in_array($area, ['contents', 'template'], true)) {
            return null;
        }
        $relPath = str_replace('\\', '/', $relPath);
        if ($relPath === '' || preg_match('~[\x00-\x1f]~', $relPath)) {
            return null;
        }
        $ext = strtolower(pathinfo($relPath, PATHINFO_EXTENSION));
        if (!isset(self::PREVIEW_ASSET_TYPES[$ext])) {
            return null;
        }
        $all = $this->loadAll();
        $baseDir = canonicalPath($all['resolvedConfig']['docRoot'] . '/' . $area);
        if (!is_dir($baseDir) || is_link($baseDir)) {
            return null;
        }
        $current = $baseDir;
        foreach (explode('/', $relPath) as $part) {
            if ($part === '' || $part === '.' || $part === '..' || str_starts_with($part, '.')) {
                return null;
            }
            $current .= '/' . $part;
            if (is_link($current)) {
                return null;
            }
        }
        $resolved = realpath($current);
        if ($resolved === false || !is_file($resolved)) {
            return null;
        }
        $resolved = str_replace('\\', '/', $resolved);
        if (!pathWithin($resolved, $baseDir)) {
            return null;
        }
        return ['path' => $resolved, 'mime' => self::PREVIEW_ASSET_TYPES[$ext]];
    }

    /**
     * 監視対象ディレクトリ・ファイルの軽量スナップショットを返す。
     *
     * @return array{config: string, table: string, assets: array<string, string>}
     */
    public function snapshotWatchedFiles(): array
    {
        $configSigs = [];
        foreach ($this->configScopeFiles() as $scope => $path) {
            $configSigs[] = $scope . '=' . $this->fileSignature($path);
        }
        $configSig = implode('|', $configSigs);
        $tablePath = dirname($this->configPath) . '/mghtable.json';
        $docRoot = dirname(dirname($this->configPath));
        try {
            $raw = loadJson($this->configPath);
            $tablePath = canonicalPath(absolutePath(dirname($this->configPath), (string) ($raw['site']['tableFile'] ?? 'mghtable.json')));
            $docRoot = canonicalPath(absolutePath(dirname($this->configPath), (string) ($raw['site']['docRoot'] ?? '..')));
        } catch (\Throwable) {
            // 編集中の一時的な JSON 破損時は既定パスで監視を継続
        }

        $tableSig = $this->fileSignature($tablePath);
        $assets = [];
        foreach (['template', 'contents'] as $dir) {
            $base = $docRoot . '/' . $dir;
            if (!is_dir($base)) {
                continue;
            }
            try {
                $iter = new \RecursiveIteratorIterator(
                    new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS)
                );
                foreach ($iter as $file) {
                    if (!$file->isFile() || $file->isLink()) {
                        continue;
                    }
                    $full = str_replace('\\', '/', $file->getPathname());
                    $rel = ltrim(substr($full, strlen($docRoot)), '/');
                    $assets[$rel] = $file->getMTime() . ':' . $file->getSize();
                }
            } catch (\Throwable) {
            }
        }
        ksort($assets);

        return [
            'config' => $configSig,
            'table' => $tableSig,
            'assets' => $assets,
        ];
    }

    private function fileSignature(string $path): string
    {
        clearstatcache(true, $path);
        if (!is_file($path)) {
            return 'missing';
        }
        return (filemtime($path) ?: 0) . ':' . (filesize($path) ?: 0);
    }

    private function safeDocRootPath(string $docRoot, string $relPath): ?string
    {
        if ($relPath === '' || str_contains($relPath, "\0") || preg_match('~^(?![a-z]:/)[a-z][a-z0-9+.-]*:~i', $relPath)) {
            return null;
        }
        $abs = canonicalPath(absolutePath($docRoot, $relPath));
        if (!pathWithin($abs, canonicalPath($docRoot))) {
            return null;
        }
        return $abs;
    }

    private function toDocRelativePath(string $docRoot, string $value): string
    {
        $abs = $this->safeDocRootPath($docRoot, $value);
        if ($abs === null) {
            return str_replace('\\', '/', $value);
        }
        $root = rtrim(canonicalPath($docRoot), '/');
        if (str_starts_with(strtolower($abs), strtolower($root . '/'))) {
            return substr($abs, strlen($root) + 1);
        }
        return str_replace('\\', '/', $value);
    }

    private function assertEditableAssetPath(string $docRoot, string $relPath, bool $mustExist): string
    {
        $relPath = str_replace('\\', '/', trim($relPath));
        $relPath = ltrim($relPath, './');
        if ($relPath === '' || preg_match('~[\x00-\x1f]~', $relPath) || str_starts_with($relPath, '/') || preg_match('~^[a-zA-Z]:~', $relPath)) {
            throw new InvalidArgumentException("不正なファイルパスです: $relPath");
        }
        $parts = explode('/', $relPath);
        if (!in_array($parts[0], ['template', 'contents'], true)) {
            throw new InvalidArgumentException("編集可能なパスは template/ または contents/ 配下のみです: $relPath");
        }
        $allowedEditableExts = ['html', 'htm', 'css', 'js', 'mjs', 'json', 'txt', 'md', 'svg', 'xml'];
        $ext = strtolower(pathinfo($relPath, PATHINFO_EXTENSION));
        if ($ext === '' || !in_array($ext, $allowedEditableExts, true)) {
            throw new InvalidArgumentException("編集可能な拡張子ではありません: $relPath");
        }
        foreach ($parts as $part) {
            if ($part === '' || $part === '.' || $part === '..' || str_starts_with($part, '.') || preg_match('~[*?"<>|:]~', $part) || rtrim($part, ' .') !== $part) {
                throw new InvalidArgumentException("許可されないパス要素が含まれています: $relPath");
            }
            $stem = strtoupper(explode('.', $part, 2)[0]);
            if (in_array($stem, self::WINDOWS_RESERVED, true)) {
                throw new InvalidArgumentException("予約されたファイル名は使用できません: $part");
            }
        }
        $root = rtrim(canonicalPath($docRoot), '/');
        $full = normalizePath($root . '/' . $relPath);
        if (!pathWithin($full, $root)) {
            throw new InvalidArgumentException("docRoot 外へのアクセスは禁止されています: $relPath");
        }
        // 存在する祖先・自身にシンボリックリンクがないか検査
        $check = $root;
        foreach ($parts as $part) {
            $check .= '/' . $part;
            if (is_link($check)) {
                throw new InvalidArgumentException("シンボリックリンク経由のアクセスは禁止されています: $relPath");
            }
        }
        if ($mustExist && !is_file($full)) {
            throw new InvalidArgumentException("ファイルが見つかりません: $relPath");
        }
        return $full;
    }

    private function assertSafeContentId(string $id): void
    {
        if ($id === '.' || $id === '..' || preg_match('~[\\\\/:*?"<>|\x00-\x1f]~', $id) || rtrim($id, ' .') !== $id) {
            throw new InvalidArgumentException("contentid に使用できない文字が含まれています: $id");
        }
        $stem = strtoupper(explode('.', $id, 2)[0]);
        if (in_array($stem, self::WINDOWS_RESERVED, true)) {
            throw new InvalidArgumentException("contentid に予約名は使用できません: $id");
        }
    }

    private function normalizeGroupRecord(array $group): array
    {
        $out = [];
        $out['level'] = isset($group['level']) ? (int) $group['level'] : 1;
        $out['parent'] = (string) ($group['parent'] ?? '');
        $out['groupid'] = trim((string) ($group['groupid'] ?? ''));
        if ($out['groupid'] === '') {
            throw new InvalidArgumentException('groupid は必須です。');
        }
        if (array_key_exists('caption', $group) && ((string) $group['caption'] !== '' || empty($group['contents']))) {
            $out['caption'] = (string) $group['caption'];
        }
        if (array_key_exists('option', $group) && $group['option'] !== null) {
            $out['option'] = $this->normalizeGroupOption($group['option']);
        }
        if (array_key_exists('width', $group) && $group['width'] !== '' && $group['width'] !== null) {
            $out['width'] = (int) $group['width'];
        }
        if (array_key_exists('url', $group)) {
            $out['url'] = (string) $group['url'];
        }
        if (array_key_exists('target', $group)) {
            $out['target'] = (string) $group['target'];
        }
        if (array_key_exists('contents', $group) && is_array($group['contents']) && $group['contents'] !== []) {
            if (array_is_list($group['contents'])) {
                throw new InvalidArgumentException('group.contents は contentid をキーとするオブジェクトである必要があります。');
            }
            $normContents = [];
            foreach ($group['contents'] as $cid => $entry) {
                $cidStr = trim((string) $cid);
                if ($cidStr === '' || !is_array($entry)) {
                    throw new InvalidArgumentException('group.contents の各パターンには有効な contentid とオブジェクトが必要です。');
                }
                $this->assertSafeContentId($cidStr);
                $normEntry = [];
                if (array_key_exists('caption', $entry)) {
                    $normEntry['caption'] = (string) $entry['caption'];
                }
                if (array_key_exists('width', $entry) && $entry['width'] !== '' && $entry['width'] !== null) {
                    $normEntry['width'] = (int) $entry['width'];
                }
                if (array_key_exists('option', $entry) && $entry['option'] !== null) {
                    $normEntry['option'] = $this->normalizeGroupOption($entry['option']);
                }
                foreach ($entry as $ek => $ev) {
                    if (!is_string($ek) || $ek === '' || array_key_exists($ek, $normEntry) || in_array($ek, ['level', 'parent', 'groupid', 'default'], true)) {
                        continue;
                    }
                    $normEntry[$ek] = is_scalar($ev) ? (string) $ev : $ev;
                }
                $normContents[$cidStr] = $normEntry;
            }
            if ($normContents !== []) {
                $out['contents'] = $normContents;
            }
        }
        foreach ($group as $k => $v) {
            if (!array_key_exists($k, $out) && $k !== 'contents' && is_string($k) && $k !== '') {
                $out[$k] = is_scalar($v) ? (string) $v : $v;
            }
        }
        return $out;
    }

    private function normalizeContentRecord(array $content): array
    {
        $out = [];
        $out['groupid'] = trim((string) ($content['groupid'] ?? ''));
        $out['pageid'] = trim((string) ($content['pageid'] ?? ($content['contentid'] ?? '')));
        $out['template'] = trim((string) ($content['template'] ?? ''));
        $templateTablet = trim((string) ($content['templateTablet'] ?? ''));
        if ($templateTablet !== '') {
            $out['templateTablet'] = $templateTablet;
        }
        $templateMobile = trim((string) ($content['templateMobile'] ?? ''));
        if ($templateMobile !== '') {
            $out['templateMobile'] = $templateMobile;
        }
        if (array_key_exists('option', $content) && $content['option'] !== null) {
            $out['option'] = $this->normalizeContentOption($content['option']);
        }
        if (array_key_exists('width', $content) && $content['width'] !== '' && $content['width'] !== null) {
            $out['width'] = (int) $content['width'];
        }

        $contentsMap = [];
        if (isset($content['contents']) && is_array($content['contents']) && !array_is_list($content['contents'])) {
            foreach ($content['contents'] as $cid => $entry) {
                $cidStr = trim((string) $cid);
                if ($cidStr === '' || !is_array($entry)) {
                    continue;
                }
                $normEntry = [];
                if (array_key_exists('caption', $entry)) {
                    $normEntry['caption'] = (string) $entry['caption'];
                }
                if (array_key_exists('default', $entry)) {
                    if (!is_bool($entry['default'])) {
                        throw new InvalidArgumentException("contents.$cidStr.default は true / false で指定してください。");
                    }
                    if ($entry['default'] === true) {
                        $normEntry['default'] = true;
                    }
                }
                if (array_key_exists('lastupd', $entry) && $entry['lastupd'] !== '') {
                    $normEntry['lastupd'] = (string) $entry['lastupd'];
                }
                if (array_key_exists('option', $entry) && $entry['option'] !== null) {
                    $normEntry['option'] = $this->normalizeContentOption($entry['option']);
                }
                if (array_key_exists('width', $entry) && $entry['width'] !== '' && $entry['width'] !== null) {
                    $normEntry['width'] = (int) $entry['width'];
                }
                foreach ($entry as $k => $v) {
                    if (!array_key_exists($k, $normEntry) && $k !== 'default' && is_string($k) && $k !== '' && $v !== null && $v !== '') {
                        $normEntry[$k] = is_scalar($v) ? (string) $v : $v;
                    }
                }
                $contentsMap[$cidStr] = $normEntry;
            }
        } else {
            // フラット入力のフォールバック（ja 既定パターンとして格納）
            $ja = [];
            if (array_key_exists('caption', $content)) {
                $ja['caption'] = (string) $content['caption'];
            }
            $ja['default'] = true;
            if (array_key_exists('lastupd', $content) && $content['lastupd'] !== '') {
                $ja['lastupd'] = (string) $content['lastupd'];
            }
            foreach ($content as $k => $v) {
                if (!in_array($k, ['groupid', 'pageid', 'contentid', 'template', 'templateTablet', 'templateMobile', 'option', 'width', 'caption', 'lastupd', 'contents'], true)
                    && is_string($k) && $k !== '' && $v !== null && $v !== '') {
                    $ja[$k] = is_scalar($v) ? (string) $v : $v;
                }
            }
            $contentsMap['ja'] = $ja;
        }
        $out['contents'] = $contentsMap;
        return $out;
    }

    /**
     * グループの option オブジェクトを厳密検証・正規化する（旧整数ビット値は拒否）。
     */
    private function normalizeGroupOption(mixed $raw): array
    {
        if (!is_array($raw) || ($raw !== [] && array_is_list($raw))) {
            throw new InvalidArgumentException('グループの option は boolean フラグのオブジェクト形式で指定してください。');
        }
        $keys = ['menuDropdown', 'menuBarPages', 'groupMenuPages'];
        $out = [];
        foreach ($keys as $k) {
            if (array_key_exists($k, $raw)) {
                if (!is_bool($raw[$k])) {
                    throw new InvalidArgumentException("グループの option.$k は true / false で指定してください。");
                }
                $out[$k] = $raw[$k];
            } else {
                $out[$k] = false;
            }
        }
        return $out;
    }

    /**
     * コンテンツの option オブジェクトを厳密検証・正規化する（旧整数ビット値は拒否）。
     */
    private function normalizeContentOption(mixed $raw): array
    {
        if (!is_array($raw) || ($raw !== [] && array_is_list($raw))) {
            throw new InvalidArgumentException('コンテンツの option は boolean フラグのオブジェクト形式で指定してください。');
        }
        $out = [];
        if (array_key_exists('hideInMenu', $raw)) {
            if (!is_bool($raw['hideInMenu'])) {
                throw new InvalidArgumentException('コンテンツの option.hideInMenu は true / false で指定してください。');
            }
            $out['hideInMenu'] = $raw['hideInMenu'];
        } else {
            $out['hideInMenu'] = false;
        }
        return $out;
    }

    /**
     * 親グループの直下サブツリー末尾のインデックスを返す。
     */
    private function findSubtreeEndIndex(array $groups, string $parentId): int
    {
        $parentIdx = null;
        $parentLevel = null;
        foreach ($groups as $i => $g) {
            if (($g['groupid'] ?? '') === $parentId) {
                $parentIdx = $i;
                $parentLevel = (int) ($g['level'] ?? 0);
                break;
            }
        }
        if ($parentIdx === null) {
            return count($groups);
        }
        $i = $parentIdx + 1;
        while ($i < count($groups) && (int) ($groups[$i]['level'] ?? 0) > $parentLevel) {
            ++$i;
        }
        return $i;
    }

    /**
     * 親子関係に従って level を再計算する（循環参照や親不在時は元値を維持）。
     */
    private function recalculateLevels(array $groups): array
    {
        $byId = [];
        foreach ($groups as $g) {
            $id = (string) ($g['groupid'] ?? '');
            if ($id !== '' && !isset($byId[$id])) {
                $byId[$id] = $g;
            }
        }
        foreach ($groups as &$g) {
            $id = (string) ($g['groupid'] ?? '');
            if ($id === 'root') {
                $g['level'] = 0;
                continue;
            }
            $depth = 0;
            $cur = (string) ($g['parent'] ?? '');
            $seen = [$id => true];
            while ($cur !== '' && isset($byId[$cur]) && !isset($seen[$cur]) && $depth < 50) {
                $seen[$cur] = true;
                ++$depth;
                if ($cur === 'root') {
                    $g['level'] = $depth;
                    break;
                }
                $cur = (string) ($byId[$cur]['parent'] ?? '');
            }
        }
        unset($g);
        return $groups;
    }

    private function atomicWriteJson(string $path, array $data): void
    {
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
        $tmp = $path . '.tmp.' . bin2hex(random_bytes(4));
        file_put_contents($tmp, $json);
        if (!@rename($tmp, $path)) {
            @unlink($path);
            if (!rename($tmp, $path)) {
                @unlink($tmp);
                throw new RuntimeException("JSON の保存に失敗しました: $path");
            }
        }
    }

    /**
     * 2 スコープ（site / studio）別の新階層スキーマ定義。
     */
    public static function configSchemaByScope(): array
    {
        return [
            'site' => [
                'site.endpoint' => ['category' => 'site', 'type' => 'string', 'required' => true, 'default' => '', 'label' => 'エンドポイント', 'desc' => 'サイトの URL パスプレフィックス（例: /reference、ドメインルート公開時は空文字）。'],
                'site.topPage' => ['category' => 'site', 'type' => 'string', 'required' => true, 'default' => '/index.html', 'label' => 'トップページパス', 'desc' => 'エンドポイント基準のトップページパス（例: /index.html）。'],
                'site.docRoot' => ['category' => 'site', 'type' => 'string', 'required' => true, 'default' => '..', 'label' => 'ドキュメントルート', 'desc' => 'contents/ と template/ を置くサイトパッケージのルート（mghsite.json 基準の相対パス）。'],
                'site.webAssetRoot' => ['category' => 'site', 'type' => 'string', 'required' => false, 'default' => '', 'label' => '公開素材ルート', 'desc' => '公開用 contents/・template/ の親ディレクトリ。空文字時は docRoot を使用。'],
                'site.tableFile' => ['category' => 'site', 'type' => 'string', 'required' => false, 'default' => 'mghtable.json', 'label' => '管理テーブルファイル', 'desc' => 'グループ・コンテンツ定義 JSON。省略時は mghtable.json。'],
                'site.template' => ['category' => 'site', 'type' => 'string', 'required' => true, 'default' => './template/default', 'label' => 'テンプレート基準パス (PC)', 'desc' => 'docRoot からのテンプレートディレクトリ相対パス（${template} に展開）。'],
                'site.templateTablet' => ['category' => 'site', 'type' => 'string', 'required' => false, 'default' => '', 'label' => 'テンプレート基準パス (タブレット)', 'desc' => 'タブレット表示時のテンプレートディレクトリ相対パス（空文字時は PC 用にフォールバック）。'],
                'site.templateMobile' => ['category' => 'site', 'type' => 'string', 'required' => false, 'default' => '', 'label' => 'テンプレート基準パス (モバイル)', 'desc' => 'モバイル表示時のテンプレートディレクトリ相対パス（空文字時はタブレット→PC 用にフォールバック）。'],
                'site.defaultTitle' => ['category' => 'site', 'type' => 'string', 'required' => true, 'default' => 'サンプルサイト', 'label' => '既定ページタイトル', 'desc' => '通常ページ・エラー画面のタイトル。空文字時はテンプレートのタイトルを使用。'],
                'site.docTypeRule' => ['category' => 'site', 'type' => 'string', 'required' => false, 'default' => '^<!DOCTYPE html>$', 'label' => 'DOCTYPE 検証ルール', 'desc' => '取り込む本文の先頭行に適用する PCRE2 正規表現。空文字で無効。'],
                'site.writeState' => ['category' => 'site', 'type' => 'boolean', 'required' => false, 'default' => true, 'label' => '状態ファイル自動更新', 'desc' => 'Web 公開時のアクセスカウンタ・バナー位置・日別アクセスログ・アクセス集計の自動更新を有効にします。false にした場合はアクセスカウンタの加算やアクセス集計（ランキング）が行われません（保存済みデータの読み取り表示のみ）。'],

                'responsive.enabled' => ['category' => 'responsive', 'type' => 'boolean', 'required' => false, 'default' => true, 'label' => 'レスポンシブ機能有効', 'desc' => 'PC / タブレット / モバイルのテンプレート切替および mgh タグのレスポンシブ属性を有効にします。'],
                'responsive.tabletMaxWidth' => ['category' => 'responsive', 'type' => 'integer', 'required' => false, 'min' => 320, 'max' => 3840, 'default' => 1024, 'label' => 'タブレット最大幅 (px)', 'desc' => 'この幅以下（かつモバイル最大幅超）をタブレットと判定します（既定 1024px）。'],
                'responsive.mobileMaxWidth' => ['category' => 'responsive', 'type' => 'integer', 'required' => false, 'min' => 240, 'max' => 2560, 'default' => 767, 'label' => 'モバイル最大幅 (px)', 'desc' => 'この幅以下をモバイルと判定します（既定 767px）。'],

                'pathConvert.img' => ['category' => 'pathConvert', 'type' => 'boolean', 'required' => true, 'default' => true, 'label' => 'src パス変換', 'desc' => 'HTML の src 属性のパス変換を有効にします。'],
                'pathConvert.background' => ['category' => 'pathConvert', 'type' => 'boolean', 'required' => true, 'default' => true, 'label' => 'background パス変換', 'desc' => 'HTML の background 属性のパス変換を有効にします。'],
                'pathConvert.href' => ['category' => 'pathConvert', 'type' => 'boolean', 'required' => true, 'default' => true, 'label' => 'href パス変換', 'desc' => 'HTML の href 属性のパス変換を有効にします。'],
                'pathConvert.url' => ['category' => 'pathConvert', 'type' => 'boolean', 'required' => true, 'default' => true, 'label' => 'CSS url() パス変換', 'desc' => 'CSS の url(...) 内のパス変換を有効にします。'],
                'pathConvert.absolute' => ['category' => 'pathConvert', 'type' => 'boolean', 'required' => true, 'default' => false, 'label' => '絶対パス出力', 'desc' => 'false で相対パス、true で絶対パスとして出力します。'],

                'replaceWord' => ['category' => 'replaceWord', 'type' => 'object', 'required' => false, 'default' => [], 'label' => '文字列置換ルール', 'desc' => '全タグ展開後の正規表現置換（キー: 正規表現、値: 置換文字列）。'],

                'counter.file' => ['category' => 'counter', 'type' => 'string', 'required' => true, 'default' => '../runtime/data/counter.dat', 'label' => 'アクセスカウンタファイル', 'desc' => 'サイト別のアクセスカウンタ状態ファイル。'],
                'counter.useCookie' => ['category' => 'counter', 'type' => 'boolean', 'required' => true, 'default' => true, 'label' => 'Cookie 重複防止', 'desc' => 'Cookie による同日重複カウント防止（有効期限 24 時間）。'],
                'counter.ipRestriction' => ['category' => 'counter', 'type' => 'boolean', 'required' => true, 'default' => true, 'label' => '同一 IP 制限', 'desc' => 'Cookie 不在時の同一 IP 再加算を制限します（最大 50 件保持）。'],
                'counter.commaSeparate' => ['category' => 'counter', 'type' => 'boolean', 'required' => true, 'default' => true, 'label' => 'カンマ区切り', 'desc' => 'カウンタ表示を 3 桁ごとにカンマ区切りします。'],
                'counter.fixedNumber' => ['category' => 'counter', 'type' => 'integer', 'required' => true, 'min' => 0, 'default' => 9, 'label' => 'ゼロ埋め最小桁数', 'desc' => 'カウンタをゼロ埋めする最小桁数（0 以上）。'],

                'banner.counterFile' => ['category' => 'banner', 'type' => 'string', 'required' => true, 'default' => '../runtime/data/banner_counter.dat', 'label' => 'バナーカウンタファイル', 'desc' => 'ローテーションバナーの表示位置を保存するファイル。'],

                'accessReport.logFile' => ['category' => 'accessReport', 'type' => 'string', 'required' => false, 'default' => '', 'label' => '日別アクセスログ', 'desc' => '日別アクセスログ保存先（%s は YYYYMMDD）。空文字で無効。'],
                'accessReport.logCount' => ['category' => 'accessReport', 'type' => 'integer', 'required' => false, 'min' => 1, 'default' => 31, 'label' => 'アクセスログ保持日数', 'desc' => '保持する日別ログの数（1 以上）。'],
                'accessReport.reportFile' => ['category' => 'accessReport', 'type' => 'string', 'required' => false, 'default' => '../runtime/data/access_report.dat', 'label' => 'アクセス集計ファイル', 'desc' => 'アクセス集計結果の保存先。'],
                'accessReport.sumDays' => ['category' => 'accessReport', 'type' => 'integer', 'required' => false, 'min' => 1, 'default' => 7, 'label' => '累積集計日数', 'desc' => '昨日からさかのぼって累積集計する日数（1 以上）。'],
                'accessReport.excludeContents' => ['category' => 'accessReport', 'type' => 'string_list', 'required' => true, 'default' => ['top'], 'label' => '集計除外 contentid', 'desc' => 'カンマ区切りで集計対象外の contentid を指定（JSON 上は配列として保存）。'],
            ],
            'studio' => [
                'server.host' => ['category' => 'server', 'type' => 'string', 'required' => true, 'default' => '127.0.0.1', 'label' => '待受ホスト', 'desc' => 'セキュリティ保護のため 127.0.0.1（ループバック）固定。'],
                'server.port' => ['category' => 'server', 'type' => 'integer', 'required' => true, 'min' => 1024, 'max' => 65535, 'default' => 5173, 'label' => '既定待受ポート', 'desc' => 'CLI --port 省略時の待受ポート番号（1024〜65535）。次回起動時から反映。'],
                'server.autoPort' => ['category' => 'server', 'type' => 'boolean', 'required' => true, 'default' => true, 'label' => '空きポート自動採番', 'desc' => 'port が使用中のときに自動で空きポートを探すかどうか。'],
                'server.openBrowser' => ['category' => 'server', 'type' => 'boolean', 'required' => true, 'default' => false, 'label' => '起動時にブラウザー自動表示', 'desc' => 'serve 起動時に自動で既定ブラウザーを開くかどうか。'],

                'watch.intervalMs' => ['category' => 'watch', 'type' => 'integer', 'required' => true, 'min' => 50, 'max' => 10000, 'default' => 250, 'label' => 'ファイル監視間隔 (ms)', 'desc' => '自動リフレッシュのための監視周期（ミリ秒）。次回起動時から反映。'],
                'watch.debounceMs' => ['category' => 'watch', 'type' => 'integer', 'required' => true, 'min' => 0, 'max' => 5000, 'default' => 200, 'label' => '変更デバウンス (ms)', 'desc' => '連続したファイル保存をまとめる待機時間（ミリ秒）。次回起動時から反映。'],

                'workspace.sitesDir' => ['category' => 'workspace', 'type' => 'string', 'required' => true, 'default' => '../../sites', 'label' => 'サイト格納ディレクトリ', 'desc' => 'サイトパッケージ群が格納されているディレクトリ（mghstudio.json からの相対パス）。'],
                'workspace.upperLevelAccess' => ['category' => 'workspace', 'type' => 'boolean', 'required' => true, 'default' => false, 'label' => '上位階層アクセス許可', 'desc' => 'docRoot 外のファイル参照を許可するかどうか（通常は false）。'],

                'log.file' => ['category' => 'log', 'type' => 'string', 'required' => false, 'default' => '', 'label' => '診断ログファイル', 'desc' => 'mghstudio 専用の診断ログ出力先。空文字で無効。'],
                'log.maxSize' => ['category' => 'log', 'type' => 'integer', 'required' => true, 'min' => 1024, 'default' => 1024000, 'label' => 'ログ最大サイズ (bytes)', 'desc' => 'ログローテーションのしきい値バイト数。'],

                'lock.dir' => ['category' => 'lock', 'type' => 'string', 'required' => true, 'default' => '${docRoot}/runtime/locks', 'label' => 'ロックディレクトリ', 'desc' => '排他ロックの保存先ディレクトリ（${docRoot} 展開可）。'],
                'lock.retryCount' => ['category' => 'lock', 'type' => 'integer', 'required' => true, 'min' => 0, 'default' => 50, 'label' => 'ロック再試行回数', 'desc' => 'ロック取得失敗時のリトライ回数。'],
                'lock.waitTime' => ['category' => 'lock', 'type' => 'number', 'required' => true, 'min' => 0, 'default' => 0.2, 'label' => 'ロック待機時間 (秒)', 'desc' => 'ロック再試行ごとの待機時間（秒）。'],
                'lock.timeOut' => ['category' => 'lock', 'type' => 'number', 'required' => true, 'min' => 1, 'default' => 10, 'label' => 'ロックタイムアウト (秒)', 'desc' => 'ロック取得の最大待機時間（秒）。'],
            ],
        ];
    }

    /** システム管理用の予約ディレクトリ名（サイト候補・新規作成名から除外） */
    private const SYSTEM_DIR_NAMES = [
        'mghcore', 'mghserver', 'mghstudio', 'mghtool',
        'conf', 'doc', 'tests', 'vendor', 'dist', 'build', 'node_modules',
        'bin', 'runtime', 'licenses', 'ai',
    ];

    /**
     * ローカル環境で利用可能なサイトパッケージ一覧を検出して返す。
     *
     * @return array{
     *   currentPath: string,
     *   newSiteParent: string,
     *   newSiteParentLabel: string,
     *   sites: list<array{path: string, name: string, label: string, title: string, active: bool, deletable: bool}>
     * }
     */
    public function listSitesPayload(): array
    {
        $sites = self::discoverSites($this->siteDir, $this->mghRoot);
        $newParent = self::defaultNewSiteParent($this->siteDir, $this->mghRoot);
        return [
            'currentPath' => $this->siteDir,
            'newSiteParent' => $newParent,
            'newSiteParentLabel' => self::formatSiteLabel($newParent, $this->mghRoot),
            'sites' => $sites,
        ];
    }

    /**
     * 現在サイト・同階層兄弟・ワークスペース標準配置（sites/*）・mghstudio.json(workspace.sitesDir) から
     * 有効なサイトパッケージを探索する。
     *
     * @return list<array{path: string, name: string, label: string, title: string, active: bool, deletable: bool}>
     */
    public static function discoverSites(string $currentSiteDir, string $mghRoot): array
    {
        $currentNorm = rtrim(canonicalPath($currentSiteDir), '/');
        $rootNorm = rtrim(canonicalPath($mghRoot), '/');
        $candidates = [];

        $addIfSite = static function (string $dir) use (&$candidates): bool {
            if (!is_dir($dir) || is_link($dir)) {
                return false;
            }
            $real = realpath($dir);
            if ($real === false) {
                return false;
            }
            $norm = rtrim(str_replace('\\', '/', $real), '/');
            if (!self::hasSiteConfigInDir($norm)) {
                return false;
            }
            foreach ($candidates as $existing) {
                if (pathsEqual($existing, $norm)) {
                    return true;
                }
            }
            $candidates[] = $norm;
            return true;
        };

        // 1. 現在開いているサイト
        $addIfSite($currentNorm);

        // 2. 現在のサイトと同じ親ディレクトリ配下の兄弟サイト
        $parent = rtrim(str_replace('\\', '/', dirname($currentNorm)), '/');
        if ($parent !== '' && is_dir($parent)) {
            $isRootParent = pathsEqual($parent, $rootNorm);
            foreach (self::listChildDirs($parent) as $child) {
                $base = strtolower(basename($child));
                if (str_starts_with($base, '.') || ($isRootParent && in_array($base, self::SYSTEM_DIR_NAMES, true))) {
                    continue;
                }
                $addIfSite($child);
            }
        }

        // 3. ワークスペース標準配置（site/・site/* および sites/* / sites/*/*）
        if (!$addIfSite("$rootNorm/site") && is_dir("$rootNorm/site")) {
            foreach (self::listChildDirs("$rootNorm/site") as $child) {
                if (!$addIfSite($child)) {
                    foreach (self::listChildDirs($child) as $grandChild) {
                        $addIfSite($grandChild);
                    }
                }
            }
        }
        if (is_dir("$rootNorm/sites")) {
            foreach (self::listChildDirs("$rootNorm/sites") as $child) {
                if (!$addIfSite($child)) {
                    foreach (self::listChildDirs($child) as $grandChild) {
                        $addIfSite($grandChild);
                    }
                }
            }
        }

        // 4. mghstudio.json の workspace.sitesDir 配下を探索
        try {
            $studioSitesDir = self::resolveStudioSitesDir();
            if ($studioSitesDir !== null && is_dir($studioSitesDir)) {
                if (!$addIfSite($studioSitesDir)) {
                    foreach (self::listChildDirs($studioSitesDir) as $child) {
                        if (!$addIfSite($child)) {
                            foreach (self::listChildDirs($child) as $grandChild) {
                                $addIfSite($grandChild);
                            }
                        }
                    }
                }
            }
        } catch (\Throwable) {
        }

        usort($candidates, static function (string $a, string $b) use ($rootNorm): int {
            $la = self::formatSiteLabel($a, $rootNorm);
            $lb = self::formatSiteLabel($b, $rootNorm);
            return strnatcasecmp($la, $lb);
        });

        $total = count($candidates);
        $list = [];
        foreach ($candidates as $path) {
            $title = '';
            try {
                $cfgFile = "$path/conf/mghsite.json";
                if (is_file($cfgFile)) {
                    $cfg = loadJson($cfgFile);
                    $title = is_string($cfg['site']['defaultTitle'] ?? null) ? $cfg['site']['defaultTitle'] : '';
                }
            } catch (\Throwable) {
            }
            $list[] = [
                'path' => $path,
                'name' => basename($path),
                'label' => self::formatSiteLabel($path, $rootNorm),
                'title' => $title,
                'active' => pathsEqual($path, $currentNorm),
                'deletable' => $total > 1 && self::isSafeDeletableSiteDir($path, $rootNorm),
            ];
        }
        return $list;
    }

    /**
     * 新規サイト作成時の既定親ディレクトリを返す。
     */
    public static function defaultNewSiteParent(string $currentSiteDir, string $mghRoot): string
    {
        $currentNorm = rtrim(canonicalPath($currentSiteDir), '/');
        $rootNorm = rtrim(canonicalPath($mghRoot), '/');
        $parent = rtrim(str_replace('\\', '/', dirname($currentNorm)), '/');
        if (pathsEqual($parent, $rootNorm)) {
            return "$rootNorm/sites";
        }
        return $parent;
    }

    /**
     * 新しいサイトパッケージを作成し、作成した絶対ディレクトリパスを返す。
     */
    public function createNewSite(string $name, string $title = ''): string
    {
        $name = trim($name);
        if ($name === '' || $name === '.' || $name === '..' || !preg_match('~^[A-Za-z0-9._-]+$~', $name)) {
            throw new InvalidArgumentException('サイト名は半角英数字・ハイフン・アンダースコア・ドットのみで指定してください。');
        }
        $stem = strtoupper(explode('.', $name, 2)[0]);
        if (in_array($stem, self::WINDOWS_RESERVED, true)
            || in_array(strtolower($name), [...self::SYSTEM_DIR_NAMES, 'sites'], true)) {
            throw new InvalidArgumentException("予約された名前はサイト名に使用できません: $name");
        }

        $parent = self::defaultNewSiteParent($this->siteDir, $this->mghRoot);
        $targetDir = rtrim($parent, '/') . '/' . $name;
        if (file_exists($targetDir)) {
            throw new InvalidArgumentException("同名のサイトまたはファイルが既に存在します: $name");
        }

        require_once __DIR__ . '/Packager.php';
        Packager::initSite($targetDir);

        $title = trim($title);
        if ($title !== '') {
            $siteJsonPath = "$targetDir/conf/mghsite.json";
            $cfg = loadJson($siteJsonPath);
            if (!isset($cfg['site']) || !is_array($cfg['site'])) {
                $cfg['site'] = [];
            }
            $cfg['site']['defaultTitle'] = $title;
            $this->atomicWriteJson($siteJsonPath, $cfg);

            $tplPath = "$targetDir/template/default/page.html";
            if (is_file($tplPath)) {
                $html = readUtf8($tplPath);
                $escaped = htmlspecialchars($title, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');
                $updated = preg_replace('~<title>.*?</title>~is', "<title>$escaped</title>", $html, 1);
                if (is_string($updated)) {
                    file_put_contents($tplPath, $updated);
                }
            }
        }

        $real = realpath($targetDir);
        return rtrim(str_replace('\\', '/', $real !== false ? $real : $targetDir), '/');
    }

    /**
     * 削除対象サイトを検証し、必要なら切替先サイトを返す。実ファイル削除は deleteSiteDirectory() で実行する。
     *
     * @return array{target: string, nextSiteDir: ?string}
     */
    public function prepareDeleteSite(string $targetPath): array
    {
        $sites = self::discoverSites($this->siteDir, $this->mghRoot);
        if (count($sites) <= 1) {
            throw new InvalidArgumentException('最後の 1 サイトは削除できません。');
        }
        $matched = null;
        $sameParentFallback = null;
        $anyFallback = null;
        $targetParent = rtrim(str_replace('\\', '/', dirname($targetPath)), '/');
        foreach ($sites as $site) {
            if (pathsEqual($site['path'], $targetPath)) {
                $matched = $site;
            } else {
                if ($anyFallback === null) {
                    $anyFallback = $site;
                }
                $siteParent = rtrim(str_replace('\\', '/', dirname($site['path'])), '/');
                if ($sameParentFallback === null && pathsEqual($siteParent, $targetParent)) {
                    $sameParentFallback = $site;
                }
            }
        }
        $fallback = $sameParentFallback ?? $anyFallback;
        if ($matched === null) {
            throw new InvalidArgumentException('削除対象のサイトが見つかりません。');
        }
        if (!$matched['deletable'] || !self::isSafeDeletableSiteDir($matched['path'], $this->mghRoot)) {
            throw new InvalidArgumentException('安全のため、このディレクトリは削除できません。');
        }
        $next = pathsEqual($matched['path'], $this->siteDir) ? ($fallback['path'] ?? null) : null;
        return ['target' => $matched['path'], 'nextSiteDir' => $next];
    }

    /**
     * 検証済みのサイトディレクトリを再帰的に削除する。
     */
    public static function removeSiteDirectory(string $targetDir, string $mghRoot): void
    {
        if (!self::isSafeDeletableSiteDir($targetDir, $mghRoot)) {
            throw new InvalidArgumentException('安全のため、このディレクトリは削除できません。');
        }
        $iter = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($targetDir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iter as $item) {
            if ($item->isDir() && !$item->isLink()) {
                if (!@rmdir($item->getPathname())) {
                    throw new RuntimeException('ディレクトリを削除できませんでした: ' . $item->getPathname());
                }
            } else {
                if (!@unlink($item->getPathname())) {
                    throw new RuntimeException('ファイルを削除できませんでした: ' . $item->getPathname());
                }
            }
        }
        if (!@rmdir($targetDir)) {
            throw new RuntimeException("サイトディレクトリを削除できませんでした: $targetDir");
        }
    }

    private static function hasSiteConfigInDir(string $dir): bool
    {
        return is_file("$dir/conf/mghsite.json") || is_file("$dir/conf/mghconfig.json");
    }

    /**
     * @return list<string>
     */
    private static function listChildDirs(string $parent): array
    {
        $entries = @scandir($parent);
        if ($entries === false) {
            return [];
        }
        $dirs = [];
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $full = rtrim($parent, '/') . '/' . $entry;
            if (is_dir($full) && !is_link($full)) {
                $dirs[] = $full;
            }
        }
        return $dirs;
    }

    private static function formatSiteLabel(string $path, string $mghRoot): string
    {
        $norm = rtrim(str_replace('\\', '/', $path), '/');
        $root = rtrim(str_replace('\\', '/', $mghRoot), '/');
        if (pathsEqual($norm, $root)) {
            return '.';
        }
        $prefix = $root . '/';
        if (pathsEqual(substr($norm, 0, strlen($prefix)), $prefix)) {
            return substr($norm, strlen($prefix));
        }
        return basename($norm);
    }

    private static function isSafeDeletableSiteDir(string $targetPath, string $mghRoot): bool
    {
        if ($targetPath === '' || is_link($targetPath) || !is_dir($targetPath)) {
            return false;
        }
        $real = realpath($targetPath);
        if ($real === false) {
            return false;
        }
        $norm = rtrim(str_replace('\\', '/', $real), '/');
        $rootNorm = rtrim(canonicalPath($mghRoot), '/');
        if (preg_match('~^(?:[a-z]:|//[^/]+/[^/]+)?/?$~i', $norm)) {
            return false;
        }
        // Merge HTML パッケージ本体またはその祖先は削除不可
        if (pathWithin($rootNorm, $norm)) {
            return false;
        }
        return self::hasSiteConfigInDir($norm);
    }

    /**
     * 全設定項目のフラットなスキーマ定義（後方互換用）。
     */
    public static function configSchema(): array
    {
        $all = [];
        foreach (self::configSchemaByScope() as $items) {
            foreach ($items as $k => $v) {
                $all[$k] = $v;
            }
        }
        return $all;
    }
}
