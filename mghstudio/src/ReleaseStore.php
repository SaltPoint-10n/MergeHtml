<?php

declare(strict_types=1);

namespace MergeHtml\Studio;

use InvalidArgumentException;
use RuntimeException;
use function MergeHtml\Core\{absolutePath, canonicalPath, loadConfigJson, loadJson, relativePath};
use const MergeHtml\Core\MGH_CONFIG_VER;

/**
 * mghstudio 専用のリリースコンフィグセット（mghstudio/conf/releases/<name>.json）の
 * CRUD 管理と、mghtool release の呼び出し・エクスプローラー自動表示を担う。
 */
final class ReleaseStore
{
    public readonly string $releasesDir;
    public readonly string $mghRoot;

    public function __construct(string $mghRoot, ?string $releasesDir = null)
    {
        $resolvedRoot = realpath($mghRoot);
        $this->mghRoot = rtrim(str_replace('\\', '/', $resolvedRoot !== false ? $resolvedRoot : $mghRoot), '/');
        $dir = $releasesDir ?: (dirname(__DIR__) . '/conf/releases');
        $this->releasesDir = rtrim(str_replace('\\', '/', $dir), '/');
    }

    /**
     * リリースコンフィグセット一覧と、選択可能なワークスペースサイト一覧を返す。
     */
    public function listReleasesPayload(SiteStore $siteStore): array
    {
        $items = [];
        if (is_dir($this->releasesDir)) {
            $entries = @scandir($this->releasesDir) ?: [];
            sort($entries, SORT_STRING);
            foreach ($entries as $entry) {
                if (!str_ends_with($entry, '.json')) {
                    continue;
                }
                $full = $this->releasesDir . '/' . $entry;
                if (!is_file($full)) {
                    continue;
                }
                $stem = substr($entry, 0, -5);
                try {
                    $cfg = loadConfigJson($full);
                    $relSec = is_array($cfg['release'] ?? null) ? $cfg['release'] : [];
                    $type = strtolower(trim((string) ($relSec['type'] ?? 'dynamic')));
                    if (!in_array($type, ['dynamic', 'static'], true)) {
                        $type = 'dynamic';
                    }
                    $srvSec = is_array($cfg['server'] ?? null) ? $cfg['server'] : [];
                    $sitesSec = is_array($cfg['sites'] ?? null) ? $cfg['sites'] : [];
                    $staticSec = is_array($cfg['static'] ?? null) ? $cfg['static'] : [];
                    $outputDirRaw = (string) ($relSec['outputDir'] ?? '');
                    $resolvedOutput = $outputDirRaw !== ''
                        ? canonicalPath(absolutePath($this->releasesDir, $outputDirRaw))
                        : canonicalPath($this->mghRoot . '/dist/' . $stem);
                    $staticSitesRaw = [];
                    if (is_array($staticSec['sites'] ?? null)) {
                        $staticSitesRaw = $staticSec['sites'];
                    } elseif (is_string($staticSec['siteDir'] ?? null) && trim($staticSec['siteDir']) !== '') {
                        $staticSitesRaw = [[
                            'siteDir' => $staticSec['siteDir'],
                            'mode' => $staticSec['mode'] ?? 'all',
                            'groupId' => $staticSec['groupId'] ?? '',
                            'targetId' => $staticSec['targetId'] ?? '',
                        ]];
                    }
                    $staticSiteNames = [];
                    foreach ($staticSitesRaw as $ss) {
                        if (is_array($ss) && !empty($ss['siteDir']) && is_string($ss['siteDir'])) {
                            $staticSiteNames[] = basename(rtrim(str_replace('\\', '/', trim($ss['siteDir'])), '/'));
                        }
                    }
                    $firstStatic = is_array($staticSitesRaw[0] ?? null) ? $staticSitesRaw[0] : [];
                    $staticSiteDir = trim((string) ($firstStatic['siteDir'] ?? ''));
                    $staticSiteName = $staticSiteNames[0] ?? '';
                    $items[] = [
                        'name' => (string) ($relSec['name'] ?? $stem),
                        'fileName' => $stem,
                        'type' => $type,
                        'description' => (string) ($relSec['description'] ?? ''),
                        'origin' => (string) ($srvSec['origin'] ?? ''),
                        'outputDir' => $outputDirRaw,
                        'resolvedOutputDir' => $resolvedOutput,
                        'httpsRedirect' => (bool) ($relSec['httpsRedirect'] ?? false),
                        'siteCount' => $type === 'static' ? count($staticSiteNames) : count($sitesSec),
                        'staticSiteDir' => $staticSiteDir,
                        'staticSiteName' => $staticSiteName,
                        'staticSiteNames' => $staticSiteNames,
                        'staticMode' => (string) ($firstStatic['mode'] ?? 'all'),
                        'staticGroupId' => (string) ($firstStatic['groupId'] ?? ''),
                        'staticTargetId' => (string) ($firstStatic['targetId'] ?? ''),
                        'path' => canonicalPath($full),
                        'config' => $cfg,
                    ];
                } catch (\Throwable $e) {
                    $items[] = [
                        'name' => $stem,
                        'fileName' => $stem,
                        'type' => 'dynamic',
                        'description' => '',
                        'origin' => '',
                        'outputDir' => '',
                        'resolvedOutputDir' => '',
                        'httpsRedirect' => false,
                        'siteCount' => 0,
                        'staticSiteDir' => '',
                        'staticSiteName' => '',
                        'staticSiteNames' => [],
                        'staticMode' => 'all',
                        'staticGroupId' => '',
                        'staticTargetId' => '',
                        'path' => canonicalPath($full),
                        'error' => $e->getMessage(),
                        'config' => null,
                    ];
                }
            }
        }

        $discovered = SiteStore::discoverSites($siteStore->siteDir, $this->mghRoot);
        $availableSites = [];
        foreach ($discovered as $site) {
            $endpoint = '';
            $groups = [];
            $targets = [];
            try {
                $siteConfPath = $site['path'] . '/conf/mghsite.json';
                $siteJson = loadConfigJson($siteConfPath);
                $endpoint = (string) ($siteJson['site']['endpoint'] ?? '');
                $tableRel = (string) ($siteJson['site']['table'] ?? 'mghtable.json');
                $tablePath = canonicalPath(absolutePath(dirname($siteConfPath), $tableRel));
                if (is_file($tablePath)) {
                    $tableJson = loadJson($tablePath);
                    foreach (($tableJson['groups'] ?? []) as $g) {
                        if (!is_array($g)) {
                            continue;
                        }
                        $gid = trim((string) ($g['groupid'] ?? ''));
                        if ($gid !== '') {
                            $groups[] = [
                                'id' => $gid,
                                'title' => (string) ($g['title'] ?? ''),
                            ];
                        }
                    }
                    foreach (($tableJson['pages'] ?? []) as $p) {
                        if (!is_array($p)) {
                            continue;
                        }
                        $pid = trim((string) ($p['pageid'] ?? ''));
                        $contents = $p['contents'] ?? null;
                        if ($pid === '' || !is_array($contents) || $contents === []) {
                            continue;
                        }
                        $pTitle = (string) ($p['title'] ?? '');
                        $targets[] = [
                            'id' => $pid,
                            'label' => $pTitle !== '' ? "$pid ($pTitle)" : $pid,
                        ];
                        foreach ($contents as $cid => $cRow) {
                            $cidStr = trim((string) $cid);
                            if ($cidStr === '' || !is_array($cRow)) {
                                continue;
                            }
                            $cTitle = (string) ($cRow['title'] ?? '');
                            $fullId = "$pid/$cidStr";
                            $targets[] = [
                                'id' => $fullId,
                                'label' => $cTitle !== '' ? "$fullId ($cTitle)" : $fullId,
                            ];
                        }
                    }
                }
            } catch (\Throwable) {
            }
            $relPath = relativePath($site['path'], $this->releasesDir);
            $availableSites[] = [
                'name' => $site['name'],
                'title' => $site['title'],
                'path' => $site['path'],
                'siteDir' => $relPath,
                'endpoint' => $endpoint,
                'groups' => $groups,
                'targets' => $targets,
            ];
        }

        return [
            'releasesDir' => $this->releasesDir,
            'releases' => $items,
            'availableSites' => $availableSites,
        ];
    }

    /**
     * 指定名のリリースコンフィグセットを読み込む。
     */
    public function getRelease(string $name): array
    {
        self::assertSafeName($name);
        $path = $this->releasesDir . '/' . $name . '.json';
        if (!is_file($path)) {
            throw new InvalidArgumentException("リリースコンフィグセットが見つかりません: $name");
        }
        $cfg = loadConfigJson($path);
        return [
            'name' => $name,
            'path' => canonicalPath($path),
            'config' => $cfg,
        ];
    }

    /**
     * リリースコンフィグセットを検証して保存する（新規作成・更新・リネーム）。
     */
    public function saveRelease(array $payload, ?string $originalName = null): array
    {
        $ver = defined('MergeHtml\\Core\\MGH_CONFIG_VER') ? MGH_CONFIG_VER : '2.1.0';
        $payloadVer = isset($payload['configVer']) && is_string($payload['configVer']) && trim($payload['configVer']) !== ''
            ? trim($payload['configVer'])
            : '';
        if ($payloadVer !== '' && function_exists('MergeHtml\\Core\\isSupportedConfigVersion') && \MergeHtml\Core\isSupportedConfigVersion($payloadVer)) {
            $ver = $payloadVer;
        }
        $relSec = is_array($payload['release'] ?? null) ? $payload['release'] : [];
        $srvSec = is_array($payload['server'] ?? null) ? $payload['server'] : [];
        $logSec = is_array($payload['log'] ?? null) ? $payload['log'] : [];
        $lockSec = is_array($payload['lock'] ?? null) ? $payload['lock'] : [];
        $sitesSec = is_array($payload['sites'] ?? null) ? $payload['sites'] : [];
        $staticSec = is_array($payload['static'] ?? null) ? $payload['static'] : [];

        $name = trim((string) ($relSec['name'] ?? ''));
        self::assertSafeName($name);

        $type = strtolower(trim((string) ($relSec['type'] ?? 'dynamic')));
        if (!in_array($type, ['dynamic', 'static'], true)) {
            throw new InvalidArgumentException("リリース形式（release.type）は 'dynamic' または 'static' で指定してください。");
        }

        $outputDir = trim((string) ($relSec['outputDir'] ?? ''));
        if ($outputDir === '') {
            $outputDir = '../../../dist/' . $name;
        }

        if ($type === 'static') {
            $rawStaticSites = [];
            if (is_array($staticSec['sites'] ?? null)) {
                $rawStaticSites = $staticSec['sites'];
            } elseif (is_string($staticSec['siteDir'] ?? null) && trim($staticSec['siteDir']) !== '') {
                $rawStaticSites = [[
                    'siteDir' => $staticSec['siteDir'],
                    'mode' => $staticSec['mode'] ?? 'all',
                    'groupId' => $staticSec['groupId'] ?? '',
                    'targetId' => $staticSec['targetId'] ?? '',
                ]];
            }
            if ($rawStaticSites === []) {
                throw new InvalidArgumentException('静的出力の対象サイトを 1 つ以上選択してください。');
            }

            $normalizedStaticSites = [];
            $seenStaticIds = [];
            foreach ($rawStaticSites as $idx => $entry) {
                if (!is_array($entry)) {
                    throw new InvalidArgumentException("static.sites[$idx] の形式が不正です。");
                }
                $siteDir = trim((string) ($entry['siteDir'] ?? ''));
                if ($siteDir === '') {
                    throw new InvalidArgumentException("static.sites[$idx].siteDir を指定してください。");
                }
                $resolvedSite = canonicalPath(absolutePath($this->releasesDir, $siteDir));
                if (!is_file("$resolvedSite/conf/mghsite.json")) {
                    throw new InvalidArgumentException("対象サイトの設定ファイルが見つかりません: $resolvedSite/conf/mghsite.json");
                }
                $siteId = basename($resolvedSite);
                if (isset($seenStaticIds[$siteId])) {
                    throw new InvalidArgumentException("同一サイト名（$siteId）を重複して選択できません。");
                }
                $seenStaticIds[$siteId] = true;

                $mode = strtolower(trim((string) ($entry['mode'] ?? 'all')));
                if (!in_array($mode, ['all', 'group', 'target'], true)) {
                    throw new InvalidArgumentException("static.sites[$idx].mode は 'all'・'group'・'target' のいずれかで指定してください。");
                }
                $groupId = trim((string) ($entry['groupId'] ?? ''));
                $targetId = trim((string) ($entry['targetId'] ?? ''));
                if ($mode === 'group' && $groupId === '') {
                    throw new InvalidArgumentException("サイト「{$siteId}」でグループ指定時は対象グループ ID を選択してください。");
                }
                if ($mode === 'target' && $targetId === '') {
                    throw new InvalidArgumentException("サイト「{$siteId}」で単一ページ指定時は対象ページ / コンテンツ ID を選択してください。");
                }

                $normalizedStaticSites[] = [
                    'siteDir' => $siteDir,
                    'mode' => $mode,
                    'groupId' => $mode === 'group' ? $groupId : '',
                    'targetId' => $mode === 'target' ? $targetId : '',
                ];
            }

            $normalized = [
                'configVer' => $ver,
                'release' => [
                    'name' => $name,
                    'type' => 'static',
                    'description' => trim((string) ($relSec['description'] ?? '')),
                    'outputDir' => $outputDir,
                ],
                'static' => [
                    'pack' => array_key_exists('pack', $staticSec) ? (bool) $staticSec['pack'] : true,
                    'clear' => array_key_exists('clear', $staticSec) ? (bool) $staticSec['clear'] : false,
                    'sites' => $normalizedStaticSites,
                ],
            ];
        } else {
            $origin = rtrim(trim((string) ($srvSec['origin'] ?? '')), '/');
            if ($origin !== '') {
                $parts = parse_url($origin);
                if (!$parts || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true) || empty($parts['host'])) {
                    throw new InvalidArgumentException("公開先オリジン（server.origin）はホスト名を含む http:// または https:// URL で指定してください。");
                }
            }

            if ($sitesSec === []) {
                throw new InvalidArgumentException('公開対象サイトを 1 つ以上選択してください。');
            }

            $normalizedSites = [];
            $defaultHosts = [];
            foreach ($sitesSec as $idx => $entry) {
                if (!is_array($entry)) {
                    throw new InvalidArgumentException("sites[$idx] の形式が不正です。");
                }
                $siteDir = trim((string) ($entry['siteDir'] ?? ''));
                if ($siteDir === '') {
                    throw new InvalidArgumentException("sites[$idx].siteDir を指定してください。");
                }
                $resolvedSite = canonicalPath(absolutePath($this->releasesDir, $siteDir));
                if (!is_file("$resolvedSite/conf/mghsite.json")) {
                    throw new InvalidArgumentException("sites[$idx] のサイト設定ファイルが見つかりません: $resolvedSite/conf/mghsite.json");
                }
                $row = [
                    'siteDir' => $siteDir,
                    'enabled' => array_key_exists('enabled', $entry) ? (bool) $entry['enabled'] : true,
                ];
                $isDefault = array_key_exists('default', $entry) ? (bool) $entry['default'] : false;
                if ($isDefault) {
                    $row['default'] = true;
                }
                if (array_key_exists('endpoint', $entry) && $entry['endpoint'] !== null) {
                    $ep = trim((string) $entry['endpoint']);
                    if ($ep !== '' && !str_starts_with($ep, '/')) {
                        throw new InvalidArgumentException("sites[$idx].endpoint は空文字または '/' で始まるパスで指定してください。");
                    }
                    $row['endpoint'] = $ep;
                }
                $effectiveOrigin = $origin;
                if (isset($entry['origin']) && is_string($entry['origin']) && trim($entry['origin']) !== '') {
                    $rowOrigin = rtrim(trim($entry['origin']), '/');
                    $op = parse_url($rowOrigin);
                    if (!$op || !in_array(strtolower($op['scheme'] ?? ''), ['http', 'https'], true) || empty($op['host'])) {
                        throw new InvalidArgumentException("sites[$idx].origin は有効な HTTP(S) URL で指定してください。");
                    }
                    $row['origin'] = $rowOrigin;
                    $effectiveOrigin = $rowOrigin;
                } elseif ($origin === '') {
                    throw new InvalidArgumentException("server.origin または sites[$idx].origin を指定してください。");
                }
                if ($isDefault) {
                    $defaultHost = strtolower((string) (parse_url($effectiveOrigin, PHP_URL_HOST) ?? ''));
                    if (isset($defaultHosts[$defaultHost])) {
                        throw new InvalidArgumentException("同一ホストに対して既定サイト（default: true）は 1 つまでしか指定できません: $defaultHost");
                    }
                    $defaultHosts[$defaultHost] = true;
                }
                $normalizedSites[] = $row;
            }

            $normalized = [
                'configVer' => $ver,
                'release' => [
                    'name' => $name,
                    'type' => 'dynamic',
                    'description' => trim((string) ($relSec['description'] ?? '')),
                    'outputDir' => $outputDir,
                    'httpsRedirect' => (bool) ($relSec['httpsRedirect'] ?? true),
                ],
                'server' => [
                    'origin' => $origin,
                    'dataDir' => trim((string) ($srvSec['dataDir'] ?? '../data')) ?: '../data',
                    'upperLevelAccess' => (bool) ($srvSec['upperLevelAccess'] ?? false),
                ],
                'sites' => $normalizedSites,
                'log' => [
                    'file' => trim((string) ($logSec['file'] ?? '../logs/mghserver.log')),
                    'maxSize' => max(1024, (int) ($logSec['maxSize'] ?? 1024000)),
                ],
                'lock' => [
                    'dir' => trim((string) ($lockSec['dir'] ?? '${dataDir}/locks')) ?: '${dataDir}/locks',
                    'retryCount' => max(0, (int) ($lockSec['retryCount'] ?? 50)),
                    'waitTime' => max(0.0, (float) ($lockSec['waitTime'] ?? 0.2)),
                    'timeOut' => max(1.0, (float) ($lockSec['timeOut'] ?? 10)),
                ],
            ];
        }

        if (!is_dir($this->releasesDir) && !mkdir($this->releasesDir, 0777, true) && !is_dir($this->releasesDir)) {
            throw new RuntimeException("リリース設定ディレクトリを作成できません: {$this->releasesDir}");
        }

        $targetPath = $this->releasesDir . '/' . $name . '.json';
        if ($originalName !== null && $originalName !== '' && $originalName !== $name) {
            self::assertSafeName($originalName);
            if (is_file($targetPath)) {
                throw new InvalidArgumentException("同名のリリースコンフィグセットが既に存在します: $name");
            }
        }

        $json = json_encode($normalized, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
        $tmp = $targetPath . '.tmp.' . bin2hex(random_bytes(4));
        if (file_put_contents($tmp, $json, LOCK_EX) === false) {
            throw new RuntimeException("一時ファイルへ書き込めません: $tmp");
        }
        if (!@rename($tmp, $targetPath)) {
            @unlink($targetPath);
            if (!rename($tmp, $targetPath)) {
                @unlink($tmp);
                throw new RuntimeException("リリース設定を保存できません: $targetPath");
            }
        }

        if ($originalName !== null && $originalName !== '' && $originalName !== $name) {
            $oldPath = $this->releasesDir . '/' . $originalName . '.json';
            if (is_file($oldPath)) {
                @unlink($oldPath);
            }
        }

        return [
            'name' => $name,
            'path' => canonicalPath($targetPath),
            'config' => $normalized,
        ];
    }

    /**
     * リリースコンフィグセットを削除する。
     */
    public function deleteRelease(string $name): array
    {
        self::assertSafeName($name);
        $path = $this->releasesDir . '/' . $name . '.json';
        if (!is_file($path)) {
            throw new InvalidArgumentException("リリースコンフィグセットが見つかりません: $name");
        }
        if (!@unlink($path)) {
            throw new RuntimeException("リリースコンフィグセットを削除できません: $path");
        }
        return ['deleted' => $name];
    }

    /**
     * mghtool release を呼び出して 1 フォルダ完結の公開パッケージを生成し、
     * 正常完了時に OS のファイルエクスプローラーで出力フォルダを自動表示する。
     */
    public function buildRelease(string $name, ?string $outputDirOverride = null, bool $openExplorer = true, string $lang = 'en'): array
    {
        self::assertSafeName($name);
        $configPath = canonicalPath($this->releasesDir . '/' . $name . '.json');
        if (!is_file($configPath)) {
            throw new InvalidArgumentException("リリースコンフィグセットが見つかりません: $name");
        }
        $toolIndex = $this->mghRoot . '/mghtool/index.php';
        if (!is_file($toolIndex)) {
            throw new RuntimeException("mghtool/index.php が見つかりません: $toolIndex");
        }

        $safeLang = self::normalizeReleaseLang($lang);
        $cmd = [
            PHP_BINARY,
            $toolIndex,
            'release',
            '-f',
            '--config=' . $configPath,
            '--encode=UTF-8',
            '--lang=' . $safeLang,
        ];
        if ($outputDirOverride !== null && trim($outputDirOverride) !== '') {
            $resolvedOverride = canonicalPath(absolutePath($this->releasesDir, trim($outputDirOverride)));
            $cmd[] = '--output=' . $resolvedOverride;
        }

        $desc = [
            0 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $proc = proc_open($cmd, $desc, $pipes, $this->mghRoot);
        if (!is_resource($proc)) {
            throw new RuntimeException('mghtool release の起動に失敗しました。');
        }
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($proc);

        $log = trim($stdout . ($stderr !== '' ? "\n" . $stderr : ''));
        if ($exitCode !== 0) {
            throw new RuntimeException($log !== '' ? $log : "mghtool release が異常終了しました (code=$exitCode)");
        }

        $outputDir = '';
        $fileCount = 0;
        $siteCount = 0;
        if (preg_match('~^output\s*:\s*(.+)$~m', $stdout, $m)) {
            $outputDir = trim($m[1]);
        }
        if (preg_match('~^files\s*:\s*(\d+)$~m', $stdout, $m)) {
            $fileCount = (int) $m[1];
        }
        if (preg_match('~^sites\s*:\s*(\d+)$~m', $stdout, $m)) {
            $siteCount = (int) $m[1];
        }

        $noExplorerEnv = getenv('MGH_STUDIO_NO_EXPLORER');
        $suppressExplorer = ($noExplorerEnv !== false && $noExplorerEnv !== '' && $noExplorerEnv !== '0');
        $explorerOpened = false;
        if ($openExplorer && !$suppressExplorer && $outputDir !== '' && is_dir($outputDir)) {
            self::openFolderInExplorer($outputDir);
            $explorerOpened = true;
        }

        $releaseType = 'dynamic';
        try {
            $loaded = loadConfigJson($configPath);
            $tVal = strtolower(trim((string) ($loaded['release']['type'] ?? 'dynamic')));
            if (in_array($tVal, ['dynamic', 'static'], true)) {
                $releaseType = $tVal;
            }
        } catch (\Throwable) {
        }

        return [
            'ok' => true,
            'name' => $name,
            'type' => $releaseType,
            'outputDir' => $outputDir,
            'fileCount' => $fileCount,
            'siteCount' => $siteCount,
            'explorerOpened' => $explorerOpened,
            'log' => $log,
        ];
    }

    /**
     * 作成したパッケージフォルダを OS のファイルエクスプローラーで開く。
     */
    public static function openFolderInExplorer(string $dir): void
    {
        $real = realpath($dir);
        if ($real === false || !is_dir($real)) {
            return;
        }
        if (PHP_OS_FAMILY === 'Windows') {
            $winPath = str_replace('/', '\\', $real);
            $proc = @proc_open(
                ['explorer.exe', $winPath],
                [0 => ['file', 'NUL', 'r'], 1 => ['file', 'NUL', 'w'], 2 => ['file', 'NUL', 'w']],
                $pipes
            );
            if (is_resource($proc)) {
                proc_close($proc);
            }
        } elseif (PHP_OS_FAMILY === 'Darwin') {
            exec('open ' . escapeshellarg($real) . ' >/dev/null 2>&1 &');
        } else {
            exec('xdg-open ' . escapeshellarg($real) . ' >/dev/null 2>&1 &');
        }
    }

    private static function normalizeReleaseLang(string $raw): string
    {
        $lower = strtolower(str_replace('_', '-', trim($raw)));
        $map = [
            'en' => 'en',
            'ja' => 'ja',
            'jp' => 'ja',
            'zh' => 'zh-CN',
            'zh-cn' => 'zh-CN',
            'zh-hans' => 'zh-CN',
            'es' => 'es',
            'fr' => 'fr',
            'de' => 'de',
            'pt' => 'pt',
        ];
        if (isset($map[$lower])) {
            return $map[$lower];
        }
        $prefix = explode('-', $lower, 2)[0];
        return $map[$prefix] ?? 'en';
    }

    private static function assertSafeName(string $name): void
    {
        if ($name === '' || $name === '.' || $name === '..' || !preg_match('~^[A-Za-z0-9._-]+$~', $name)) {
            throw new InvalidArgumentException('リリース名は半角英数字・ハイフン・アンダースコア・ドットのみで指定してください。');
        }
    }
}
