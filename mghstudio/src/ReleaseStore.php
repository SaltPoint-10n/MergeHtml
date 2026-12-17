<?php

declare(strict_types=1);

namespace MergeHtml\Studio;

use InvalidArgumentException;
use RuntimeException;
use function MergeHtml\Core\{absolutePath, canonicalPath, loadConfigJson, relativePath};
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
                    $srvSec = is_array($cfg['server'] ?? null) ? $cfg['server'] : [];
                    $sitesSec = is_array($cfg['sites'] ?? null) ? $cfg['sites'] : [];
                    $outputDirRaw = (string) ($relSec['outputDir'] ?? '');
                    $resolvedOutput = $outputDirRaw !== ''
                        ? canonicalPath(absolutePath($this->releasesDir, $outputDirRaw))
                        : canonicalPath($this->mghRoot . '/dist/' . $stem);
                    $items[] = [
                        'name' => (string) ($relSec['name'] ?? $stem),
                        'fileName' => $stem,
                        'description' => (string) ($relSec['description'] ?? ''),
                        'origin' => (string) ($srvSec['origin'] ?? ''),
                        'outputDir' => $outputDirRaw,
                        'resolvedOutputDir' => $resolvedOutput,
                        'httpsRedirect' => (bool) ($relSec['httpsRedirect'] ?? false),
                        'siteCount' => count($sitesSec),
                        'path' => canonicalPath($full),
                        'config' => $cfg,
                    ];
                } catch (\Throwable $e) {
                    $items[] = [
                        'name' => $stem,
                        'fileName' => $stem,
                        'description' => '',
                        'origin' => '',
                        'outputDir' => '',
                        'resolvedOutputDir' => '',
                        'httpsRedirect' => false,
                        'siteCount' => 0,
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
            try {
                $siteJson = loadConfigJson($site['path'] . '/conf/mghsite.json');
                $endpoint = (string) ($siteJson['site']['endpoint'] ?? '');
            } catch (\Throwable) {
            }
            $relPath = relativePath($site['path'], $this->releasesDir);
            $availableSites[] = [
                'name' => $site['name'],
                'title' => $site['title'],
                'path' => $site['path'],
                'siteDir' => $relPath,
                'endpoint' => $endpoint,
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
        $ver = defined('MergeHtml\\Core\\MGH_CONFIG_VER') ? MGH_CONFIG_VER : '2.0.0';
        $relSec = is_array($payload['release'] ?? null) ? $payload['release'] : [];
        $srvSec = is_array($payload['server'] ?? null) ? $payload['server'] : [];
        $logSec = is_array($payload['log'] ?? null) ? $payload['log'] : [];
        $lockSec = is_array($payload['lock'] ?? null) ? $payload['lock'] : [];
        $sitesSec = is_array($payload['sites'] ?? null) ? $payload['sites'] : [];

        $name = trim((string) ($relSec['name'] ?? ''));
        self::assertSafeName($name);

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

        $outputDir = trim((string) ($relSec['outputDir'] ?? ''));
        if ($outputDir === '') {
            $outputDir = '../../../dist/' . $name;
        }

        $normalized = [
            'configVer' => $ver,
            'release' => [
                'name' => $name,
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

        return [
            'ok' => true,
            'name' => $name,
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
