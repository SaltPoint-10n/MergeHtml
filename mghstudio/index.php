<?php

declare(strict_types=1);

namespace MergeHtml\Studio;

use RuntimeException;

require_once __DIR__ . '/src/RuntimeState.php';
require_once __DIR__ . '/src/Packager.php';
require_once __DIR__ . '/src/SiteStore.php';
require_once __DIR__ . '/src/ReleaseStore.php';
require_once __DIR__ . '/src/HttpServer.php';

const STUDIO_USAGE = <<<'USAGE'
Merge HTML Studio (mghstudio) - ローカル GUI 確認・編集 CLI

使い方:
  php mghstudio/index.php serve [site-dir] [--port 5173] [--daemon] [--open] [--mgh-root <path>]
      ローカル GUI サーバーを起動します（既定はフォアグラウンド常駐、Ctrl+C で停止）。
      --daemon を指定するとバックグラウンドで起動します。
      --open を指定すると起動後に既定ブラウザーを開きます。

  php mghstudio/index.php stop [site-dir]
      バックグラウンド起動中のローカル GUI サーバーを安全に停止します。

  php mghstudio/index.php open [site-dir] [--content <id>] [--group <id>] [--asset <rel-path>] [--config] [--browser]
      起動中 GUI の表示対象を切り替えます（未起動時はバックグラウンド起動）。
      VS Code のエディタ内で開く場合は「Simple Browser: Show」に返却 URL を入力してください。

  php mghstudio/index.php init <site-dir>
      最小構成のサイトパッケージ（conf / contents / template）を新規作成します。

  php mghstudio/index.php pack <site-dir> [-o <file.zip>] [--include-runtime]
      設定とコンテンツをまとめたサイトパッケージを ZIP 化します。

  php mghstudio/index.php unpack <file.zip> <dest-dir>
      サイトパッケージ ZIP を展開して構成を検証します。

USAGE;

function hasSiteConfig(string $dir): bool
{
    return is_file($dir . '/conf/mghsite.json');
}

function findFirstSiteInDir(string $parentDir): ?string
{
    if (!is_dir($parentDir)) {
        return null;
    }
    $entries = @scandir($parentDir);
    if ($entries === false) {
        return null;
    }
    foreach ($entries as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $sub = rtrim($parentDir, '/\\') . '/' . $entry;
        if (is_dir($sub) && hasSiteConfig($sub)) {
            return $sub;
        }
    }
    return null;
}

function resolveSiteDir(?string $given, array $studioConfig = []): string
{
    if ($given !== null && $given !== '') {
        if (!hasSiteConfig($given) && is_dir($given)) {
            $nested = findFirstSiteInDir($given);
            if ($nested !== null) {
                return $nested;
            }
        }
        return $given;
    }
    $env = getenv('MGH_SITE_DIR');
    if ($env !== false && $env !== '') {
        if (!hasSiteConfig($env) && is_dir($env)) {
            $nested = findFirstSiteInDir($env);
            if ($nested !== null) {
                return $nested;
            }
        }
        return $env;
    }
    $studioSitesDir = SiteStore::resolveStudioSitesDir($studioConfig);
    if ($studioSitesDir !== null && is_dir($studioSitesDir)) {
        if (hasSiteConfig($studioSitesDir)) {
            return $studioSitesDir;
        }
        $nested = findFirstSiteInDir($studioSitesDir);
        if ($nested !== null) {
            return $nested;
        }
    }
    $cwd = getcwd() ?: '.';
    foreach ([$cwd, $cwd . '/sites', dirname(__DIR__) . '/sites'] as $candidate) {
        if (hasSiteConfig($candidate)) {
            return $candidate;
        }
    }
    foreach ([$cwd . '/sites', dirname(__DIR__) . '/sites'] as $groupDir) {
        $nested = findFirstSiteInDir($groupDir);
        if ($nested !== null) {
            return $nested;
        }
    }
    return dirname(__DIR__) . '/sites';
}

function resolveMghRoot(?string $given): string
{
    if ($given !== null && $given !== '') {
        return $given;
    }
    $env = getenv('MGH_ROOT');
    if ($env !== false && $env !== '') {
        return $env;
    }
    return dirname(__DIR__);
}

function parseOptions(array $args): array
{
    $positional = [];
    $options = [];
    $valueFlags = ['--port', '--mgh-root', '--content', '--group', '--asset', '-o', '--output'];
    for ($i = 0; $i < count($args); ++$i) {
        $arg = $args[$i];
        if (str_starts_with($arg, '--') && str_contains($arg, '=')) {
            [$k, $v] = explode('=', $arg, 2);
            $options[$k] = $v;
        } elseif (in_array($arg, $valueFlags, true) && isset($args[$i + 1])) {
            $options[$arg] = $args[++$i];
        } elseif (str_starts_with($arg, '-')) {
            $options[$arg] = true;
        } else {
            $positional[] = $arg;
        }
    }
    return [$positional, $options];
}

function httpPostJson(int $port, string $path, string $token, array $payload): array
{
    $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $ctx = stream_context_create([
        'http' => [
            'method' => 'POST',
            'header' => [
                "Host: 127.0.0.1:$port",
                'Content-Type: application/json; charset=utf-8',
                "X-MghStudio-Token: $token",
            ],
            'content' => (string) $json,
            'ignore_errors' => true,
            'timeout' => 3,
        ],
    ]);
    $raw = @file_get_contents("http://127.0.0.1:$port$path", false, $ctx);
    if ($raw === false) {
        throw new RuntimeException("ローカルサーバー http://127.0.0.1:$port$path へ接続できません。");
    }
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : ['raw' => $raw];
}

function openExternalBrowser(string $url): void
{
    if (!preg_match('~^http://(?:127\.0\.0\.1|localhost):\d+(?:/[^\s"\'<>]*)?$~i', $url)) {
        return;
    }
    if (PHP_OS_FAMILY === 'Windows') {
        $proc = @proc_open(
            ['rundll32.exe', 'url.dll,FileProtocolHandler', $url],
            [0 => ['file', 'NUL', 'r'], 1 => ['file', 'NUL', 'w'], 2 => ['file', 'NUL', 'w']],
            $pipes
        );
        if (is_resource($proc)) {
            proc_close($proc);
        }
    } elseif (PHP_OS_FAMILY === 'Darwin') {
        exec('open ' . escapeshellarg($url) . ' >/dev/null 2>&1 &');
    } else {
        exec('xdg-open ' . escapeshellarg($url) . ' >/dev/null 2>&1 &');
    }
}

function spawnDaemon(string $siteDir, int $port, string $mghRoot): array
{
    $script = __FILE__;
    $cmdArgs = [
        PHP_BINARY,
        $script,
        'serve',
        $siteDir,
        '--port',
        (string) $port,
        '--mgh-root',
        $mghRoot,
    ];

    RuntimeState::clear($siteDir);
    if (PHP_OS_FAMILY === 'Windows') {
        $psQuote = static fn(string $s): string => "'" . str_replace("'", "''", $s) . "'";
        $argList = implode(',', array_map($psQuote, array_slice($cmdArgs, 1)));
        $psCmd = 'Start-Process -FilePath ' . $psQuote($cmdArgs[0]) . ' -ArgumentList @(' . $argList . ') -WindowStyle Hidden';
        $psProc = proc_open(
            ['powershell', '-NoProfile', '-NonInteractive', '-Command', $psCmd],
            [0 => ['file', 'NUL', 'r'], 1 => ['file', 'NUL', 'w'], 2 => ['file', 'NUL', 'w']],
            $psPipes
        );
        if (is_resource($psProc)) {
            proc_close($psProc);
        }
    } else {
        $escaped = implode(' ', array_map('escapeshellarg', $cmdArgs));
        exec($escaped . ' </dev/null >/dev/null 2>&1 &');
    }

    for ($i = 0; $i < 50; ++$i) {
        usleep(100000);
        $state = RuntimeState::load($siteDir);
        if ($state !== null && RuntimeState::isReachable($state)) {
            return $state;
        }
    }
    throw new RuntimeException('バックグラウンドサーバーの起動確認がタイムアウトしました。');
}

function buildFocusUrl(int $port, array $options): string
{
    $params = [];
    if (isset($options['--config'])) {
        $params['view'] = 'config';
    } elseif (isset($options['--asset'])) {
        $params['view'] = 'asset';
        $params['asset'] = (string) $options['--asset'];
    } elseif (isset($options['--content'])) {
        $params['view'] = 'page';
        $params['contentid'] = (string) $options['--content'];
    } elseif (isset($options['--group'])) {
        $params['view'] = 'page';
        $params['groupid'] = (string) $options['--group'];
    }
    $query = $params !== [] ? '?' . http_build_query($params) : '';
    return "http://127.0.0.1:$port/$query";
}

function studioCli(array $argv): int
{
    $args = array_slice($argv, 1);
    $command = $args[0] ?? '--help';
    if (in_array($command, ['--help', '-h', 'help'], true)) {
        echo STUDIO_USAGE;
        return 0;
    }

    [$positional, $options] = parseOptions(array_slice($args, 1));
    $mghRoot = resolveMghRoot(isset($options['--mgh-root']) ? (string) $options['--mgh-root'] : null);
    $studioConfig = SiteStore::loadStudioConfig();

    try {
        switch ($command) {
            case 'serve': {
                $siteDir = resolveSiteDir($positional[0] ?? null, $studioConfig);
                $serverCfg = is_array($studioConfig['server'] ?? null) ? $studioConfig['server'] : [];
                $watchCfg = is_array($studioConfig['watch'] ?? null) ? $studioConfig['watch'] : [];
                $port = isset($options['--port']) ? (int) $options['--port'] : (int) ($serverCfg['port'] ?? 5173);
                $allowAutoPort = !isset($options['--port']) && (bool) ($serverCfg['autoPort'] ?? true);
                $openBrowser = !empty($options['--open']) || (bool) ($serverCfg['openBrowser'] ?? false);
                if (!empty($options['--daemon'])) {
                    $state = spawnDaemon($siteDir, $port, $mghRoot);
                    $url = "http://127.0.0.1:{$state['port']}/";
                    echo "mghstudio をバックグラウンドで起動しました: $url\n";
                    echo "VS Code エディタ内表示: コマンドパレットで「Simple Browser: Show」を実行し URL を入力してください。\n";
                    echo "停止コマンド: php mghstudio/index.php stop " . RuntimeState::normalizeSiteDir($siteDir) . "\n";
                    if ($openBrowser) {
                        openExternalBrowser($url);
                    }
                    return 0;
                }

                $store = new SiteStore($siteDir, $mghRoot);
                $server = new HttpServer(
                    $store,
                    $port,
                    watchIntervalMs: (int) ($watchCfg['intervalMs'] ?? 250),
                    debounceMs: (int) ($watchCfg['debounceMs'] ?? 200),
                );
                $server->serve($allowAutoPort, static function (int $boundPort) use ($store, $openBrowser): void {
                    $url = "http://127.0.0.1:$boundPort/";
                    echo "Merge HTML Studio を起動しました: $url\n";
                    echo "対象サイト: {$store->siteDir}\n";
                    echo "VS Code エディタ内表示: コマンドパレットで「Simple Browser: Show」を実行し上記 URL を入力してください。\n";
                    echo "停止するには Ctrl+C を押してください。\n";
                    if ($openBrowser) {
                        openExternalBrowser($url);
                    }
                });
                return 0;
            }

            case 'stop': {
                $siteDir = resolveSiteDir($positional[0] ?? null, $studioConfig);
                $state = RuntimeState::load($siteDir);
                if ($state === null || !RuntimeState::isReachable($state)) {
                    RuntimeState::clear($siteDir);
                    echo "起動中の mghstudio サーバーは見つかりませんでした。\n";
                    return 0;
                }
                httpPostJson((int) $state['port'], '/api/shutdown', (string) $state['token'], []);
                for ($i = 0; $i < 30; ++$i) {
                    usleep(100000);
                    if (!RuntimeState::isReachable($state)) {
                        break;
                    }
                }
                RuntimeState::clear($siteDir);
                echo "mghstudio サーバー (127.0.0.1:{$state['port']}) を停止しました。\n";
                return 0;
            }

            case 'open': {
                $siteDir = resolveSiteDir($positional[0] ?? null, $studioConfig);
                $state = RuntimeState::load($siteDir);
                if ($state === null || !RuntimeState::isReachable($state)) {
                    $serverCfg = is_array($studioConfig['server'] ?? null) ? $studioConfig['server'] : [];
                    $port = isset($options['--port']) ? (int) $options['--port'] : (int) ($serverCfg['port'] ?? 5173);
                    $state = spawnDaemon($siteDir, $port, $mghRoot);
                }
                $port = (int) $state['port'];
                $payload = [
                    'view' => isset($options['--config']) ? 'config' : (isset($options['--asset']) ? 'asset' : 'page'),
                    'contentid' => isset($options['--content']) ? (string) $options['--content'] : null,
                    'groupid' => isset($options['--group']) ? (string) $options['--group'] : null,
                    'assetPath' => isset($options['--asset']) ? (string) $options['--asset'] : null,
                ];
                httpPostJson($port, '/api/focus', (string) $state['token'], $payload);
                $url = buildFocusUrl($port, $options);
                echo "$url\n";
                if (!empty($options['--browser'])) {
                    openExternalBrowser($url);
                }
                return 0;
            }

            case 'init': {
                $siteDir = $positional[0] ?? '';
                if ($siteDir === '') {
                    throw new RuntimeException('作成先のサイトディレクトリを指定してください: php mghstudio/index.php init <site-dir>');
                }
                $files = Packager::initSite($siteDir);
                echo "サイトパッケージを作成しました: $siteDir (" . count($files) . " ファイル)\n";
                return 0;
            }

            case 'pack': {
                $siteDir = resolveSiteDir($positional[0] ?? null, $studioConfig);
                $out = (string) ($options['-o'] ?? ($options['--output'] ?? (rtrim(str_replace('\\', '/', $siteDir), '/') . '.zip')));
                $res = Packager::packSite($siteDir, $out, !empty($options['--include-runtime']));
                echo "サイトパッケージを作成しました: {$res['zipPath']} ({$res['fileCount']} ファイル)\n";
                return 0;
            }

            case 'unpack': {
                $zip = $positional[0] ?? '';
                $dest = $positional[1] ?? '';
                if ($zip === '' || $dest === '') {
                    throw new RuntimeException('使い方: php mghstudio/index.php unpack <file.zip> <dest-dir>');
                }
                $res = Packager::unpackSite($zip, $dest);
                echo "サイトパッケージを展開しました: {$res['destDir']} ({$res['fileCount']} ファイル)\n";
                return 0;
            }

            default:
                fwrite(STDERR, "未定義のコマンドです: $command\n");
                echo STUDIO_USAGE;
                return 1;
        }
    } catch (\Throwable $e) {
        fwrite(STDERR, "エラー: " . $e->getMessage() . "\n");
        return 1;
    }
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    exit(studioCli($argv));
}
