<?php

declare(strict_types=1);

namespace MergeHtml\Tool;

use InvalidArgumentException;
use RuntimeException;
use function MergeHtml\Core\{absolutePath, canonicalPath, flattenSiteConfig, loadConfigJson, resolveServerConfigPath, resolveServerSites};

/**
 * ローカル開発用に mghserver を起動し、対象サイトの index.html リンク一覧をコンソールへ表示する。
 */

/**
 * スキーム・ホスト・ポートから origin URL を組み立てる。
 */
function buildServeOrigin(string $scheme, string $host, int $port): string
{
    $authority = str_contains($host, ':') && !str_starts_with($host, '[') ? "[$host]" : $host;
    return "$scheme://$authority:$port";
}

/**
 * URL のホストとポートを実際の待受先に合わせて書き換える。
 */
function rewriteUrlAuthority(string $url, ?string $overrideHost, ?int $overridePort): string
{
    if ($overrideHost === null && $overridePort === null) {
        return $url;
    }
    $parts = parse_url($url);
    if (!$parts || empty($parts['scheme']) || empty($parts['host'])) {
        return $url;
    }
    $scheme = $parts['scheme'];
    $host = $overrideHost ?? $parts['host'];
    $port = $overridePort ?? ($parts['port'] ?? null);
    $authority = str_contains($host, ':') && !str_starts_with($host, '[') ? "[$host]" : $host;
    if ($port !== null) {
        $authority .= ":$port";
    }
    $result = "$scheme://$authority" . ($parts['path'] ?? '');
    if (isset($parts['query']) && $parts['query'] !== '') {
        $result .= '?' . $parts['query'];
    }
    if (isset($parts['fragment']) && $parts['fragment'] !== '') {
        $result .= '#' . $parts['fragment'];
    }
    return $result;
}

/**
 * serve コマンドの引数と mghserver.json から待受先とサイト一覧を解決する。
 *
 * @param array<string, mixed> $config
 * @param list<string> $args
 * @return array{
 *     host: string,
 *     port: int,
 *     dryRun: bool,
 *     serverConfigPath: ?string,
 *     overrideSiteDir: ?string,
 *     overrideOrigin: ?string,
 *     sites: list<array{id: string, url: string, enabled: bool}>
 * }
 */
function resolveServeTarget(array $config, array $args): array
{
    $overrideHost = null;
    $overridePort = null;
    $overrideSiteDir = null;
    $dryRun = false;

    $count = count($args);
    for ($i = 0; $i < $count; $i++) {
        $arg = $args[$i];
        if ($arg === '--dry-run') {
            $dryRun = true;
            continue;
        }
        if (str_starts_with($arg, '--site=')) {
            if ($overrideSiteDir !== null) {
                throw new InvalidArgumentException(t('serve.siteOnlyOnce'));
            }
            $val = trim(substr($arg, 7));
            if ($val === '') {
                throw new InvalidArgumentException(t('serve.siteRequiresDir'));
            }
            $overrideSiteDir = $val;
            continue;
        }
        if ($arg === '--site') {
            if ($overrideSiteDir !== null) {
                throw new InvalidArgumentException(t('serve.siteOnlyOnce'));
            }
            $i++;
            if ($i >= $count || trim($args[$i]) === '') {
                throw new InvalidArgumentException(t('serve.siteRequiresDir'));
            }
            $overrideSiteDir = trim($args[$i]);
            continue;
        }
        if (str_starts_with($arg, '--host=')) {
            $overrideHost = trim(substr($arg, 7));
            if ($overrideHost === '') {
                throw new InvalidArgumentException(t('serve.hostRequired'));
            }
            continue;
        }
        if ($arg === '--host') {
            $i++;
            if ($i >= $count || trim($args[$i]) === '') {
                throw new InvalidArgumentException(t('serve.hostRequired'));
            }
            $overrideHost = trim($args[$i]);
            continue;
        }
        if (str_starts_with($arg, '--port=')) {
            $overridePort = parseServePort(substr($arg, 7));
            continue;
        }
        if ($arg === '--port') {
            $i++;
            if ($i >= $count) {
                throw new InvalidArgumentException(t('serve.portRange'));
            }
            $overridePort = parseServePort($args[$i]);
            continue;
        }
        throw new InvalidArgumentException(t('serve.unknownOption', ['arg' => $arg]));
    }

    $cwd = getcwd() ?: dirname(__DIR__);
    $resolvedOverrideSiteDir = $overrideSiteDir !== null
        ? canonicalPath(absolutePath($cwd, $overrideSiteDir))
        : null;

    $rawSites = [];
    $serverConfigPath = resolveServerConfigPath();
    $usedServerConfigPath = null;
    $baseScheme = 'http';
    $baseHost = '127.0.0.1';
    $basePort = 5000;

    $explicitConfig = getenv('MGH_CONFIG');
    if (($explicitConfig === false || $explicitConfig === '') && is_file($serverConfigPath)) {
        $usedServerConfigPath = $serverConfigPath;
        $serverData = loadConfigJson($serverConfigPath);
        $serverSection = isset($serverData['server']) && is_array($serverData['server']) ? $serverData['server'] : [];
        $baseOrigin = (string) ($serverSection['origin'] ?? '');
        if ($baseOrigin === '' && isset($serverData['sites']) && is_array($serverData['sites'])) {
            foreach ($serverData['sites'] as $row) {
                if (is_array($row) && !empty($row['origin']) && is_string($row['origin'])) {
                    $baseOrigin = $row['origin'];
                    break;
                }
            }
        }
        if ($baseOrigin !== '') {
            $originParts = parse_url($baseOrigin) ?: [];
            $baseScheme = strtolower((string) ($originParts['scheme'] ?? 'http'));
            $baseHost = (string) ($originParts['host'] ?? '127.0.0.1');
            $basePort = (int) ($originParts['port'] ?? ($baseScheme === 'https' ? 443 : 80));
        }

        $effectiveHost = $overrideHost ?? $baseHost;
        $effectivePort = $overridePort ?? $basePort;
        $overrideOrigin = ($overrideHost !== null || $overridePort !== null)
            ? buildServeOrigin($baseScheme, $effectiveHost, $effectivePort)
            : null;

        $resolvedEntries = resolveServerSites(
            $serverData,
            dirname($serverConfigPath),
            $resolvedOverrideSiteDir,
            $overrideOrigin
        );
        if (!$resolvedEntries) {
            $hint = $resolvedOverrideSiteDir ?? (string) ($serverSection['siteDir'] ?? $serverConfigPath);
            throw new RuntimeException(t('serve.noSitesFound', ['hint' => $hint]));
        }

        foreach ($resolvedEntries as $entry) {
            $siteRaw = loadConfigJson($entry['configPath']);
            $siteFlat = flattenSiteConfig($siteRaw, $entry['configPath']);
            $webRoot = rtrim($entry['webRoot'], '/');
            $topRaw = $siteFlat['topPage'] !== '' ? $siteFlat['topPage'] : '/index.html';
            if (preg_match('~^https?://~i', $topRaw)) {
                $url = $topRaw;
            } elseif (str_contains($topRaw, '${webRoot}') || str_contains($topRaw, '${WEB_ROOT}')) {
                $url = str_replace(['${webRoot}', '${WEB_ROOT}'], $webRoot, $topRaw);
            } else {
                $url = $webRoot . '/' . ltrim($topRaw, '/');
            }
            $rawSites[] = [
                'id' => $entry['id'],
                'webRoot' => $webRoot,
                'url' => $url,
                'enabled' => $entry['enabled'],
            ];
        }
    }

    if (!$rawSites) {
        $webRoot = rtrim((string) ($config['webRoot'] ?? 'http://127.0.0.1:5000'), '/');
        if ($webRoot === '') {
            $webRoot = 'http://127.0.0.1:5000';
        }
        $topPage = isset($config['topPage']) && is_string($config['topPage']) && $config['topPage'] !== ''
            ? str_replace('${webRoot}', $webRoot, $config['topPage'])
            : "$webRoot/index.html";
        if (!preg_match('~^https?://~i', $topPage)) {
            $topPage = $webRoot . '/' . ltrim($topPage, '/');
        }
        $id = trim((string) (parse_url($webRoot, PHP_URL_PATH) ?? ''), '/') ?: 'default';
        $rawSites[] = [
            'id' => $id,
            'webRoot' => $webRoot,
            'url' => $topPage,
            'enabled' => true,
        ];
    }

    $primary = $rawSites[0];
    foreach ($rawSites as $site) {
        if ($site['enabled']) {
            $primary = $site;
            break;
        }
    }
    $primaryParts = parse_url($primary['webRoot']) ?: [];
    $scheme = strtolower((string) ($primaryParts['scheme'] ?? $baseScheme));
    $host = $overrideHost ?? (string) ($primaryParts['host'] ?? $baseHost);
    $port = $overridePort ?? (int) ($primaryParts['port'] ?? $basePort);
    $finalOverrideOrigin = ($overrideHost !== null || $overridePort !== null)
        ? buildServeOrigin($scheme, $host, $port)
        : null;

    $sites = [];
    foreach ($rawSites as $site) {
        $sites[] = [
            'id' => $site['id'],
            'url' => rewriteUrlAuthority($site['url'], $overrideHost, $overridePort),
            'enabled' => $site['enabled'],
        ];
    }

    return [
        'host' => $host,
        'port' => $port,
        'dryRun' => $dryRun,
        'serverConfigPath' => $usedServerConfigPath,
        'overrideSiteDir' => $resolvedOverrideSiteDir,
        'overrideOrigin' => $finalOverrideOrigin,
        'sites' => $sites,
    ];
}

/**
 * ポート番号文字列を検証して整数に変換する。
 */
function parseServePort(string $value): int
{
    $trimmed = trim($value);
    if (!preg_match('/^\d+$/', $trimmed)) {
        throw new InvalidArgumentException(t('serve.invalidPort', ['value' => $value]));
    }
    $port = (int) $trimmed;
    if ($port < 1 || $port > 65535) {
        throw new InvalidArgumentException(t('serve.portOutOfRange', ['value' => $value]));
    }
    return $port;
}

/**
 * サイト一覧を表示してから PHP 組み込みサーバーで mghserver を起動する。
 *
 * @param array<string, mixed> $config
 * @param list<string> $args
 */
function serveServer(Console $console, array $config, array $args): int
{
    $target = resolveServeTarget($config, $args);
    $host = $target['host'];
    $port = $target['port'];
    $listenHost = str_contains($host, ':') && !str_starts_with($host, '[') ? "[$host]" : $host;

    $console->write(t('serve.start') . "\n");
    $console->write(t('serve.listening', ['url' => "http://$listenHost:$port"]) . "\n");
    $console->write(t('serve.sitesHeader') . "\n");

    $maxIdLen = 0;
    foreach ($target['sites'] as $site) {
        $len = strlen($site['id']);
        if ($len > $maxIdLen) {
            $maxIdLen = $len;
        }
    }
    foreach ($target['sites'] as $site) {
        $label = str_pad($site['id'], $maxIdLen);
        if ($site['enabled']) {
            $console->write("  - $label : {$site['url']}\n");
        } else {
            $console->write("  - $label : {$site['url']} " . t('serve.disabled') . "\n");
        }
    }

    if ($target['dryRun']) {
        return 0;
    }

    $projectRoot = dirname(__DIR__);
    $docRoot = "$projectRoot/mghserver/public";
    $router = "$docRoot/index.php";
    if (!is_file($router)) {
        throw new RuntimeException(t('serve.routerMissing', ['path' => $router]));
    }

    $console->write(t('serve.stopHint') . "\n");
    fflush(STDOUT);

    $env = getenv();
    if (!is_array($env)) {
        $env = [];
    }
    if ($target['serverConfigPath'] !== null) {
        $env['MGH_SERVER_CONFIG'] = $target['serverConfigPath'];
    }
    if ($target['overrideSiteDir'] !== null) {
        $env['MGH_SITE_DIR'] = $target['overrideSiteDir'];
    } else {
        unset($env['MGH_SITE_DIR']);
    }
    if ($target['overrideOrigin'] !== null) {
        $env['MGH_SERVER_ORIGIN'] = $target['overrideOrigin'];
    } else {
        unset($env['MGH_SERVER_ORIGIN']);
    }

    $command = [PHP_BINARY, '-S', "$listenHost:$port", '-t', $docRoot, $router];
    $process = proc_open($command, [STDIN, STDOUT, STDERR], $pipes, $projectRoot, $env);
    if (!is_resource($process)) {
        throw new RuntimeException(t('serve.startFailed'));
    }
    return proc_close($process);
}
