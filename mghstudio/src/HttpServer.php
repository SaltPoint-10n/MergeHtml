<?php

declare(strict_types=1);

namespace MergeHtml\Studio;

use InvalidArgumentException;
use JsonException;
use RuntimeException;

/**
 * PHP 8.3 標準の stream_socket_server + stream_select による
 * ローカル専用（127.0.0.1）ノンブロッキング HTTP/1.1 + SSE サーバー。
 *
 * Windows 環境でも SSE 常時接続を維持したまま複数の API・プレビューリクエストと
 * ファイル監視を同時処理できる。
 */
final class HttpServer
{
    private const MAX_BODY_BYTES = 4 * 1024 * 1024;
    private const PING_INTERVAL_SEC = 15.0;

    private readonly string $publicDir;
    private readonly string $token;
    private readonly float $watchIntervalSec;
    private readonly float $debounceSec;
    private int $port;
    private int $previewPort = 0;
    private bool $running = false;

    /** @var array<int, array{socket: resource, buffer: string, startedAt: float, isPreviewPort: bool}> */
    private array $clients = [];
    /** @var array<int, resource> */
    private array $sseClients = [];

    private array $lastSnapshot;
    /** @var array{config: bool, table: bool, assets: array<string, true>, since: float}|null */
    private ?array $pendingChanges = null;
    private float $lastWatchAt = 0.0;
    private float $lastPingAt = 0.0;

    public function __construct(
        private SiteStore $store,
        int $preferredPort = 5173,
        ?string $token = null,
        int $watchIntervalMs = 250,
        int $debounceMs = 200,
    ) {
        $this->publicDir = str_replace('\\', '/', dirname(__DIR__) . '/public');
        $this->port = $preferredPort;
        $this->token = $token ?: bin2hex(random_bytes(16));
        $this->watchIntervalSec = max(0.05, $watchIntervalMs / 1000.0);
        $this->debounceSec = max(0.0, $debounceMs / 1000.0);
        $this->lastSnapshot = $this->store->snapshotWatchedFiles();
    }

    public function getPort(): int
    {
        return $this->port;
    }

    public function getPreviewPort(): int
    {
        return $this->previewPort;
    }

    public function getToken(): string
    {
        return $this->token;
    }

    /**
     * サーバーを起動してイベントループを開始する。
     *
     * @param callable(int, string): void|null $onStarted 待受開始時のコールバック
     */
    public function serve(bool $allowAutoPort = true, ?callable $onStarted = null): void
    {
        $server = $this->bindSocket($this->port, $allowAutoPort);
        stream_set_blocking($server, false);
        $name = stream_socket_get_name($server, false);
        if (is_string($name) && preg_match('~:(\d+)$~', $name, $m)) {
            $this->port = (int) $m[1];
        }

        // プレビュー専用の別オリジン（別ポート）ソケットを待受し、GUI とオリジン分離する
        $previewServer = $this->bindSocket(0, false);
        stream_set_blocking($previewServer, false);
        $previewName = stream_socket_get_name($previewServer, false);
        if (is_string($previewName) && preg_match('~:(\d+)$~', $previewName, $pm)) {
            $this->previewPort = (int) $pm[1];
        }

        RuntimeState::save($this->store->siteDir, $this->port, $this->token, getmypid() ?: 0);
        $this->running = true;
        $this->lastWatchAt = microtime(true);
        $this->lastPingAt = microtime(true);

        if ($onStarted !== null) {
            $onStarted($this->port, $this->token);
        }

        try {
            while ($this->running) {
                $read = [$server, $previewServer];
                foreach ($this->clients as $c) {
                    $read[] = $c['socket'];
                }
                foreach ($this->sseClients as $sse) {
                    $read[] = $sse;
                }
                $write = null;
                $except = null;
                $changed = @stream_select($read, $write, $except, 0, 100000);
                if ($changed !== false && $changed > 0) {
                    foreach ($read as $sock) {
                        if ($sock === $server) {
                            $this->acceptConnections($server, false);
                            continue;
                        }
                        if ($sock === $previewServer) {
                            $this->acceptConnections($previewServer, true);
                            continue;
                        }
                        $id = (int) $sock;
                        if (isset($this->sseClients[$id])) {
                            // クライアント側切断の検出
                            $chunk = @fread($sock, 1024);
                            if ($chunk === '' || $chunk === false || feof($sock)) {
                                @fclose($sock);
                                unset($this->sseClients[$id]);
                            }
                            continue;
                        }
                        if (isset($this->clients[$id])) {
                            $this->readClient($id);
                        }
                    }
                }

                $now = microtime(true);
                if ($now - $this->lastWatchAt >= $this->watchIntervalSec) {
                    $this->lastWatchAt = $now;
                    $this->pollFiles($now);
                }
                if ($this->pendingChanges !== null && ($now - $this->pendingChanges['since']) >= $this->debounceSec) {
                    $this->flushPendingChanges();
                }
                if ($now - $this->lastPingAt >= self::PING_INTERVAL_SEC) {
                    $this->lastPingAt = $now;
                    $this->broadcastRaw(": ping\n\n");
                }
                $this->expireIdleClients($now);
            }
        } finally {
            foreach ($this->clients as $c) {
                @fclose($c['socket']);
            }
            foreach ($this->sseClients as $sse) {
                @fclose($sse);
            }
            @fclose($server);
            @fclose($previewServer);
            RuntimeState::clear($this->store->siteDir);
        }
    }

    /**
     * @return resource
     */
    private function bindSocket(int $port, bool $allowAutoPort)
    {
        $attempts = $allowAutoPort ? [$port, ...range($port + 1, min($port + 20, 65500)), 0] : [$port];
        $lastError = '';
        foreach ($attempts as $tryPort) {
            $sock = @stream_socket_server("tcp://127.0.0.1:$tryPort", $errno, $errstr);
            if ($sock !== false) {
                return $sock;
            }
            $lastError = "$errstr ($errno)";
        }
        throw new RuntimeException("ローカルポート 127.0.0.1:$port の待受に失敗しました: $lastError");
    }

    /**
     * @param resource $server
     */
    private function acceptConnections($server, bool $isPreviewPort = false): void
    {
        while (true) {
            $client = @stream_socket_accept($server, 0);
            if ($client === false) {
                break;
            }
            stream_set_blocking($client, false);
            $this->clients[(int) $client] = [
                'socket' => $client,
                'buffer' => '',
                'startedAt' => microtime(true),
                'isPreviewPort' => $isPreviewPort,
            ];
        }
    }

    private function readClient(int $id): void
    {
        $client = $this->clients[$id]['socket'];
        $data = @fread($client, 65536);
        if ($data === false || ($data === '' && feof($client))) {
            @fclose($client);
            unset($this->clients[$id]);
            return;
        }
        $this->clients[$id]['buffer'] .= $data;
        $buffer = $this->clients[$id]['buffer'];

        $headerEnd = strpos($buffer, "\r\n\r\n");
        if ($headerEnd === false) {
            if (strlen($buffer) > 32768) {
                $this->sendAndClose($id, 431, 'Request Header Fields Too Large', 'text/plain; charset=utf-8', 'Header too large');
            }
            return;
        }

        $headerRaw = substr($buffer, 0, $headerEnd);
        $lines = explode("\r\n", $headerRaw);
        $requestLine = array_shift($lines) ?: '';
        if (!preg_match('~^([A-Z]+)\s+(\S+)\s+HTTP/1\.[01]$~', $requestLine, $m)) {
            $this->sendAndClose($id, 400, 'Bad Request', 'text/plain; charset=utf-8', 'Invalid request line');
            return;
        }
        [$method, $target] = [$m[1], $m[2]];

        $headers = [];
        foreach ($lines as $line) {
            if (str_contains($line, ':')) {
                [$hName, $hVal] = explode(':', $line, 2);
                $headers[strtolower(trim($hName))] = trim($hVal);
            }
        }

        $contentLength = isset($headers['content-length']) ? (int) $headers['content-length'] : 0;
        if ($contentLength > self::MAX_BODY_BYTES) {
            $this->sendAndClose($id, 413, 'Payload Too Large', 'text/plain; charset=utf-8', 'Payload Too Large');
            return;
        }
        $body = substr($buffer, $headerEnd + 4);
        if (strlen($body) < $contentLength) {
            return; // 本文の残りを待つ
        }
        $body = substr($body, 0, $contentLength);

        $isPreviewPort = $this->clients[$id]['isPreviewPort'] ?? false;
        $this->dispatch($id, $method, $target, $headers, $body, $isPreviewPort);
    }

    private function expireIdleClients(float $now): void
    {
        foreach ($this->clients as $id => $c) {
            if ($now - $c['startedAt'] > 10.0) {
                @fclose($c['socket']);
                unset($this->clients[$id]);
            }
        }
    }

    private function dispatch(int $id, string $method, string $target, array $headers, string $body, bool $isPreviewPort = false): void
    {
        // DNS Rebinding 対策：127.0.0.1 / localhost のみ許可
        $host = $headers['host'] ?? '';
        if (!preg_match('~^(?:127\.0\.0\.1|localhost)(?::\d+)?$~i', $host)) {
            $this->sendAndClose($id, 400, 'Bad Request', 'text/plain; charset=utf-8', 'Invalid Host');
            return;
        }

        $parts = explode('?', $target, 2);
        $path = rawurldecode($parts[0]);
        $queryString = $parts[1] ?? '';
        parse_str($queryString, $query);

        // プレビュー専用ポートでは /preview/* 以外のルート（GUI・API）を一切公開しない
        if ($isPreviewPort && !str_starts_with($path, '/preview/')) {
            $this->sendAndClose($id, 404, 'Not Found', 'text/plain; charset=utf-8', 'Not Found');
            return;
        }

        // 書き込み・制御系 API のトークン・同一オリジン検証（プレビューフォーム POST は同一オリジンのみ検証）
        $isWriteMethod = in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true);
        $isPreviewFormPost = $method === 'POST' && str_starts_with($path, '/preview/');
        if ($isWriteMethod) {
            if (!$isPreviewFormPost) {
                $sentToken = $headers['x-mghstudio-token'] ?? '';
                if (!hash_equals($this->token, $sentToken)) {
                    $this->sendJson($id, 403, ['error' => '制御トークンが一致しません。']);
                    return;
                }
            }
            $origin = $headers['origin'] ?? '';
            $expectedPort = $isPreviewPort ? $this->previewPort : $this->port;
            $allowedOrigin = $origin === ''
                || preg_match('~^http://(?:127\.0\.0\.1|localhost|\[::1\]):' . $expectedPort . '$~i', $origin) === 1
                || ($isPreviewFormPost && strtolower(trim($origin)) === 'null');
            if (!$allowedOrigin) {
                $this->sendJson($id, 403, ['error' => '許可されていない Origin です。']);
                return;
            }
        }

        try {
            // SSE エンドポイント
            if ($method === 'GET' && $path === '/api/events') {
                $this->upgradeToSse($id);
                return;
            }

            // GUI フロントエンド静的資産
            if ($method === 'GET' && ($path === '/' || $path === '/index.html')) {
                $html = @file_get_contents($this->publicDir . '/index.html');
                if ($html === false) {
                    $this->sendAndClose($id, 500, 'Internal Server Error', 'text/plain; charset=utf-8', 'GUI assets not found');
                    return;
                }
                $previewOrigin = $this->previewPort > 0
                    ? "http://127.0.0.1:{$this->previewPort}"
                    : "http://127.0.0.1:{$this->port}";
                $html = str_replace(
                    ['{{MGH_STUDIO_TOKEN}}', '{{MGH_PREVIEW_ORIGIN}}'],
                    [$this->token, $previewOrigin],
                    $html
                );
                $this->sendAndClose($id, 200, 'OK', 'text/html; charset=utf-8', $html, $this->guiSecurityHeaders());
                return;
            }
            if ($method === 'GET' && $path === '/favicon.ico') {
                $logoPath = $this->publicDir . '/logo.svg';
                if (!is_file($logoPath)) {
                    $this->sendAndClose($id, 404, 'Not Found', 'text/plain; charset=utf-8', 'Not Found');
                    return;
                }
                $this->sendAndClose($id, 200, 'OK', 'image/svg+xml; charset=utf-8', (string) file_get_contents($logoPath), $this->guiSecurityHeaders());
                return;
            }
            if ($method === 'GET' && str_starts_with($path, '/assets/vendor/ace/')) {
                $relAce = substr($path, strlen('/assets/vendor/ace/'));
                if (!preg_match('~^[A-Za-z0-9._-]+\.js$~', $relAce)) {
                    $this->sendAndClose($id, 404, 'Not Found', 'text/plain; charset=utf-8', 'Not Found');
                    return;
                }
                $aceFile = $this->publicDir . '/vendor/ace/' . $relAce;
                if (!is_file($aceFile)) {
                    $this->sendAndClose($id, 404, 'Not Found', 'text/plain; charset=utf-8', 'Not Found');
                    return;
                }
                $content = (string) file_get_contents($aceFile);
                $this->sendAndClose($id, 200, 'OK', 'text/javascript; charset=utf-8', $content, $this->guiSecurityHeaders());
                return;
            }
            if ($method === 'GET' && str_starts_with($path, '/assets/')) {
                $file = basename(substr($path, 8));
                $map = [
                    'app.css' => 'text/css; charset=utf-8',
                    'app.js' => 'text/javascript; charset=utf-8',
                    'i18n.js' => 'text/javascript; charset=utf-8',
                    'logo.svg' => 'image/svg+xml; charset=utf-8',
                ];
                if (!isset($map[$file]) || !is_file($this->publicDir . '/' . $file)) {
                    $this->sendAndClose($id, 404, 'Not Found', 'text/plain; charset=utf-8', 'Not Found');
                    return;
                }
                $content = (string) file_get_contents($this->publicDir . '/' . $file);
                $this->sendAndClose($id, 200, 'OK', $map[$file], $content, $this->guiSecurityHeaders());
                return;
            }

            // API ルート
            if ($path === '/api/site' && $method === 'GET') {
                $this->sendJson($id, 200, $this->store->getSiteSummary());
                return;
            }
            if ($path === '/api/sites' && $method === 'GET') {
                $this->sendJson($id, 200, $this->store->listSitesPayload());
                return;
            }
            if ($path === '/api/sites/switch' && $method === 'POST') {
                $payload = $this->decodeJsonBody($body);
                $targetPath = trim((string) ($payload['path'] ?? ''));
                if ($targetPath === '') {
                    throw new InvalidArgumentException('切替先のサイトパスを指定してください。');
                }
                $known = $this->store->listSitesPayload()['sites'];
                $matchedPath = null;
                foreach ($known as $item) {
                    if (\MergeHtml\Core\pathsEqual($item['path'], $targetPath)) {
                        $matchedPath = $item['path'];
                        break;
                    }
                }
                if ($matchedPath === null) {
                    throw new InvalidArgumentException('指定されたサイトが一覧に見つかりません。');
                }
                $this->switchStore($matchedPath);
                $siteSummary = $this->store->getSiteSummary();
                $sitesPayload = $this->store->listSitesPayload();
                $this->broadcastEvent('reload:site', [
                    'action' => 'switch',
                    'siteDir' => $this->store->siteDir,
                    'siteName' => $siteSummary['siteName'],
                    'ts' => time(),
                ]);
                $this->sendJson($id, 200, [
                    'site' => $siteSummary,
                    'sites' => $sitesPayload,
                    'assetsList' => $this->store->listHtmlAssets(),
                ]);
                return;
            }
            if ($path === '/api/sites' && $method === 'POST') {
                $payload = $this->decodeJsonBody($body);
                $name = (string) ($payload['name'] ?? '');
                $title = (string) ($payload['title'] ?? '');
                $createdDir = $this->store->createNewSite($name, $title);
                $this->switchStore($createdDir);
                $siteSummary = $this->store->getSiteSummary();
                $sitesPayload = $this->store->listSitesPayload();
                $this->broadcastEvent('reload:site', [
                    'action' => 'create',
                    'siteDir' => $this->store->siteDir,
                    'siteName' => $siteSummary['siteName'],
                    'ts' => time(),
                ]);
                $this->sendJson($id, 200, [
                    'created' => $createdDir,
                    'site' => $siteSummary,
                    'sites' => $sitesPayload,
                    'assetsList' => $this->store->listHtmlAssets(),
                ]);
                return;
            }
            if ($path === '/api/sites' && $method === 'DELETE') {
                $payload = $this->decodeJsonBody($body);
                if (($payload['confirm'] ?? false) !== true) {
                    throw new InvalidArgumentException('サイト削除には明示的な確認（confirm: true）が必要です。');
                }
                $targetPath = trim((string) ($payload['path'] ?? ''));
                if ($targetPath === '') {
                    throw new InvalidArgumentException('削除対象のサイトパスを指定してください。');
                }
                $plan = $this->store->prepareDeleteSite($targetPath);
                $mghRoot = $this->store->mghRoot;
                if ($plan['nextSiteDir'] !== null) {
                    $this->switchStore($plan['nextSiteDir']);
                }
                SiteStore::removeSiteDirectory($plan['target'], $mghRoot);
                $siteSummary = $this->store->getSiteSummary();
                $sitesPayload = $this->store->listSitesPayload();
                $this->broadcastEvent('reload:site', [
                    'action' => 'delete',
                    'deleted' => $plan['target'],
                    'siteDir' => $this->store->siteDir,
                    'siteName' => $siteSummary['siteName'],
                    'ts' => time(),
                ]);
                $this->sendJson($id, 200, [
                    'deleted' => $plan['target'],
                    'site' => $siteSummary,
                    'sites' => $sitesPayload,
                    'assetsList' => $this->store->listHtmlAssets(),
                ]);
                return;
            }
            if ($path === '/api/config' && $method === 'GET') {
                $scope = (string) ($query['scope'] ?? 'site');
                $this->sendJson($id, 200, $this->store->getConfigData($scope));
                return;
            }
            if ($path === '/api/config' && $method === 'PUT') {
                $payload = $this->decodeJsonBody($body);
                $scope = (string) ($query['scope'] ?? ($payload['scope'] ?? 'site'));
                $values = isset($payload['values']) && is_array($payload['values']) ? $payload['values'] : $payload;
                unset($values['scope']);
                $result = $this->store->saveConfig($values, $scope);
                $this->lastSnapshot = $this->store->snapshotWatchedFiles();
                $this->broadcastEvent('reload:config', ['scope' => $scope, 'check' => $result['check'], 'source' => 'gui', 'ts' => time()]);
                $this->sendJson($id, 200, $result);
                return;
            }
            if ($path === '/api/config/upgrade' && $method === 'POST') {
                $payload = $body !== '' ? $this->decodeJsonBody($body) : [];
                $scope = (string) ($payload['scope'] ?? 'site');
                if ($scope === 'all') {
                    $siteRes = $this->store->upgradeConfig('site');
                    $studioFile = $this->store->configScopeFiles()['studio'];
                    if (is_file($studioFile)) {
                        try {
                            $this->store->upgradeConfig('studio');
                        } catch (\Throwable) {
                        }
                    }
                    $result = $siteRes;
                    $result['upgradedScopes'] = ['site', 'studio'];
                } else {
                    $result = $this->store->upgradeConfig($scope);
                    $result['upgradedScopes'] = [$scope];
                }
                $this->lastSnapshot = $this->store->snapshotWatchedFiles();
                $this->broadcastEvent('reload:config', ['scope' => $scope, 'check' => $result['site']['check'], 'source' => 'gui', 'ts' => time()]);
                $this->sendJson($id, 200, $result);
                return;
            }
            if ($path === '/api/table' && $method === 'GET') {
                $this->sendJson($id, 200, $this->store->getTableData());
                return;
            }
            if ($path === '/api/table' && $method === 'PUT') {
                $payload = $this->decodeJsonBody($body);
                $result = $this->store->saveTable($payload);
                $this->lastSnapshot = $this->store->snapshotWatchedFiles();
                $this->broadcastEvent('reload:table', ['check' => $result['site']['check'], 'source' => 'gui', 'ts' => time()]);
                $this->sendJson($id, 200, $result);
                return;
            }
            if ($path === '/api/table/groups' && in_array($method, ['POST', 'PATCH', 'DELETE'], true)) {
                $payload = $this->decodeJsonBody($body);
                if ($method === 'DELETE') {
                    $result = $this->store->deleteGroup((int) ($payload['index'] ?? -1));
                } elseif ($method === 'PATCH' && isset($payload['move'])) {
                    $result = $this->store->moveGroup((int) ($payload['index'] ?? -1), (int) $payload['move']);
                } else {
                    $index = array_key_exists('index', $payload) && $payload['index'] !== null ? (int) $payload['index'] : null;
                    $group = is_array($payload['group'] ?? null) ? $payload['group'] : $payload;
                    $insertAfter = isset($payload['insertAfter']) ? (string) $payload['insertAfter'] : null;
                    $result = $this->store->upsertGroup($group, $index, $insertAfter);
                }
                $this->lastSnapshot = $this->store->snapshotWatchedFiles();
                $this->broadcastEvent('reload:table', ['check' => $result['site']['check'], 'source' => 'gui', 'ts' => time()]);
                $this->sendJson($id, 200, $result);
                return;
            }
            if ($path === '/api/table/contents' && in_array($method, ['POST', 'PATCH', 'DELETE'], true)) {
                $payload = $this->decodeJsonBody($body);
                if ($method === 'DELETE') {
                    $result = $this->store->deleteContent((int) ($payload['index'] ?? -1));
                } elseif ($method === 'PATCH' && isset($payload['move'])) {
                    $result = $this->store->moveContent((int) ($payload['index'] ?? -1), (int) $payload['move']);
                } else {
                    $index = array_key_exists('index', $payload) && $payload['index'] !== null ? (int) $payload['index'] : null;
                    $content = is_array($payload['content'] ?? null) ? $payload['content'] : $payload;
                    $result = $this->store->upsertContent($content, $index);
                }
                $this->lastSnapshot = $this->store->snapshotWatchedFiles();
                $this->broadcastEvent('reload:table', ['check' => $result['site']['check'], 'source' => 'gui', 'ts' => time()]);
                $this->sendJson($id, 200, $result);
                return;
            }
            if ($path === '/api/assets-list' && $method === 'GET') {
                $this->sendJson($id, 200, $this->store->listHtmlAssets());
                return;
            }
            if ($path === '/api/files' && $method === 'GET') {
                $this->sendJson($id, 200, $this->store->getSiteFilesPayload());
                return;
            }
            if ($path === '/api/files' && $method === 'POST') {
                $payload = $this->decodeJsonBody($body);
                $relPath = (string) ($payload['path'] ?? '');
                $templateKind = (string) ($payload['templateKind'] ?? 'html_content');
                $title = (string) ($payload['title'] ?? '');
                $result = $this->store->createSiteFile($relPath, $templateKind, $title);
                $this->lastSnapshot = $this->store->snapshotWatchedFiles();
                $this->broadcastEvent('reload:asset', ['paths' => [$result['created']], 'check' => $result['check'], 'source' => 'gui', 'ts' => time()]);
                $this->sendJson($id, 200, $result);
                return;
            }
            if ($path === '/api/files' && $method === 'DELETE') {
                $payload = $this->decodeJsonBody($body);
                if (($payload['confirm'] ?? false) !== true) {
                    throw new InvalidArgumentException('ファイル削除には明示的な確認（confirm: true）が必要です。');
                }
                $paths = is_array($payload['paths'] ?? null) ? array_values($payload['paths']) : [];
                $result = $this->store->deleteSiteFiles($paths);
                $this->lastSnapshot = $this->store->snapshotWatchedFiles();
                $this->broadcastEvent('reload:asset', ['paths' => $result['deleted'], 'check' => $result['check'], 'source' => 'gui', 'ts' => time()]);
                $this->sendJson($id, 200, $result);
                return;
            }
            if ($path === '/api/file-content' && $method === 'GET') {
                $relPath = (string) ($query['path'] ?? '');
                $this->sendJson($id, 200, $this->store->readSiteFileContent($relPath));
                return;
            }
            if ($path === '/api/file-raw' && $method === 'GET') {
                $relPath = (string) ($query['path'] ?? '');
                $rawFile = $this->store->resolveSiteFileRaw($relPath);
                if ($rawFile === null) {
                    $this->sendAndClose($id, 404, 'Not Found', 'text/plain; charset=utf-8', 'Not Found');
                    return;
                }
                $bytes = @file_get_contents($rawFile['path']);
                if ($bytes === false) {
                    $this->sendAndClose($id, 404, 'Not Found', 'text/plain; charset=utf-8', 'Not Found');
                    return;
                }
                $this->sendAndClose($id, 200, 'OK', $rawFile['mime'], $bytes, $this->rawFileSecurityHeaders());
                return;
            }
            if ($path === '/api/asset' && $method === 'GET') {
                $relPath = (string) ($query['path'] ?? '');
                $this->sendJson($id, 200, $this->store->readAsset($relPath));
                return;
            }
            if ($path === '/api/asset' && ($method === 'PUT' || $method === 'POST')) {
                $payload = $this->decodeJsonBody($body);
                $relPath = (string) ($payload['path'] ?? ($query['path'] ?? ''));
                $content = (string) ($payload['content'] ?? '');
                $result = $this->store->writeAsset($relPath, $content, createOnly: $method === 'POST');
                $this->lastSnapshot = $this->store->snapshotWatchedFiles();
                $this->broadcastEvent('reload:asset', ['paths' => [$result['asset']['path']], 'check' => $result['check'], 'source' => 'gui', 'ts' => time()]);
                $this->sendJson($id, 200, $result);
                return;
            }
            if ($path === '/api/releases' && $method === 'GET') {
                $releaseStore = new ReleaseStore($this->store->mghRoot);
                $this->sendJson($id, 200, $releaseStore->listReleasesPayload($this->store));
                return;
            }
            if ($path === '/api/releases/detail' && $method === 'GET') {
                $releaseStore = new ReleaseStore($this->store->mghRoot);
                $name = (string) ($query['name'] ?? '');
                $this->sendJson($id, 200, $releaseStore->getRelease($name));
                return;
            }
            if ($path === '/api/releases' && ($method === 'POST' || $method === 'PUT')) {
                $payload = $this->decodeJsonBody($body);
                $originalName = isset($payload['originalName']) && is_string($payload['originalName']) ? $payload['originalName'] : null;
                $configPayload = isset($payload['config']) && is_array($payload['config']) ? $payload['config'] : $payload;
                $releaseStore = new ReleaseStore($this->store->mghRoot);
                $saved = $releaseStore->saveRelease($configPayload, $originalName);
                $this->sendJson($id, 200, [
                    'saved' => $saved,
                    'list' => $releaseStore->listReleasesPayload($this->store),
                ]);
                return;
            }
            if ($path === '/api/releases' && $method === 'DELETE') {
                $payload = $this->decodeJsonBody($body);
                $name = (string) ($payload['name'] ?? ($query['name'] ?? ''));
                $releaseStore = new ReleaseStore($this->store->mghRoot);
                $deleted = $releaseStore->deleteRelease($name);
                $this->sendJson($id, 200, [
                    'deleted' => $deleted['deleted'],
                    'list' => $releaseStore->listReleasesPayload($this->store),
                ]);
                return;
            }
            if ($path === '/api/releases/build' && $method === 'POST') {
                $payload = $this->decodeJsonBody($body);
                $name = (string) ($payload['name'] ?? '');
                $outputDir = isset($payload['outputDir']) && is_string($payload['outputDir']) ? $payload['outputDir'] : null;
                $openExplorer = array_key_exists('openExplorer', $payload) ? (bool) $payload['openExplorer'] : true;
                $lang = isset($payload['lang']) && is_string($payload['lang']) && trim($payload['lang']) !== '' ? trim($payload['lang']) : 'en';
                $releaseStore = new ReleaseStore($this->store->mghRoot);
                $result = $releaseStore->buildRelease($name, $outputDir, $openExplorer, $lang);
                $this->sendJson($id, 200, $result);
                return;
            }
            if ($path === '/api/check' && $method === 'POST') {
                $payload = $body !== '' ? $this->decodeJsonBody($body) : [];
                $checks = is_array($payload['checks'] ?? null) ? $payload['checks'] : ['g', 'c', 'r'];
                $this->sendJson($id, 200, $this->store->runCheck($checks));
                return;
            }
            if ($path === '/api/focus' && $method === 'POST') {
                $payload = $this->decodeJsonBody($body);
                $focus = [
                    'view' => (string) ($payload['view'] ?? 'page'),
                    'contentid' => isset($payload['contentid']) ? (string) $payload['contentid'] : null,
                    'groupid' => isset($payload['groupid']) ? (string) $payload['groupid'] : null,
                    'assetPath' => isset($payload['assetPath']) ? (string) $payload['assetPath'] : null,
                    'ts' => time(),
                ];
                $this->broadcastEvent('focus', $focus);
                $this->sendJson($id, 200, ['ok' => true, 'clients' => count($this->sseClients), 'focus' => $focus]);
                return;
            }
            if ($path === '/api/shutdown' && $method === 'POST') {
                $this->sendJson($id, 200, ['ok' => true, 'stopping' => true]);
                $this->running = false;
                return;
            }

            // プレビュー系ルート
            $studioOrigin = "http://127.0.0.1:{$this->port}";
            $previewHeaders = $this->previewSecurityHeaders(!$isPreviewPort);
            $corePreviewAssets = [
                '/preview/mghform.js' => 'application/javascript; charset=utf-8',
                '/preview/mghmenu.js' => 'application/javascript; charset=utf-8',
                '/preview/mghmenu.css' => 'text/css; charset=utf-8',
                '/preview/mghsearch.css' => 'text/css; charset=utf-8',
                '/preview/mghselector.css' => 'text/css; charset=utf-8',
                '/preview/mghselector.js' => 'application/javascript; charset=utf-8',
            ];
            if ($method === 'GET' && isset($corePreviewAssets[$path])) {
                $scriptPath = $this->store->mghRoot . '/mghcore/assets/' . basename($path);
                if (!is_file($scriptPath)) {
                    $this->sendAndClose($id, 404, 'Not Found', 'text/plain; charset=utf-8', 'Not Found');
                    return;
                }
                $bytes = @file_get_contents($scriptPath);
                if ($bytes === false) {
                    $this->sendAndClose($id, 404, 'Not Found', 'text/plain; charset=utf-8', 'Not Found');
                    return;
                }
                $this->sendAndClose($id, 200, 'OK', $corePreviewAssets[$path], $bytes, $previewHeaders);
                return;
            }
            if ($method === 'GET' && in_array($path, ['/preview/favicon.svg', '/preview/favicon.ico', '/preview/favicon.png'], true)) {
                $fav = $this->store->resolvePreviewFavicon();
                if ($fav === null) {
                    $this->sendAndClose($id, 404, 'Not Found', 'text/plain; charset=utf-8', 'Not Found');
                    return;
                }
                $this->sendAndClose($id, 200, 'OK', $fav['mime'], $fav['bytes'], $previewHeaders);
                return;
            }
            if ($method === 'GET' && $path === '/preview/mgh') {
                $contentId = (string) ($query['contentid'] ?? '');
                $raw = !empty($query['raw']);
                $origin = "http://$host";
                $cookies = $this->parseCookieHeader($headers['cookie'] ?? '');
                $responseCookies = [];
                $device = isset($query['device']) && is_string($query['device']) ? $query['device'] : 'pc';
                $html = $this->store->renderMergedPage($contentId, $origin, rawHtml: $raw, cookies: $cookies, responseCookies: $responseCookies, studioOrigin: $studioOrigin, device: $device);
                $contentType = $raw ? 'text/plain; charset=utf-8' : 'text/html; charset=utf-8';
                $extraHeaders = $previewHeaders;
                foreach ($responseCookies as [$cName, $cVal, $maxAge]) {
                    $extraHeaders[] = sprintf('Set-Cookie: %s=%s; Max-Age=%d; Path=/preview; HttpOnly; SameSite=Lax', $cName, $cVal, $maxAge);
                }
                $this->sendAndClose($id, 200, 'OK', $contentType, $html, $extraHeaders);
                return;
            }
            if ($method === 'GET' && $path === '/preview/search') {
                $q = (string) ($query['q'] ?? '');
                $origin = "http://$host";
                $html = $this->store->renderSearchPage($q, $origin, studioOrigin: $studioOrigin);
                $this->sendAndClose($id, 200, 'OK', 'text/html; charset=utf-8', $html, $previewHeaders);
                return;
            }
            if ($method === 'GET' && $path === '/preview/stylesw') {
                $styleId = (string) ($query['id'] ?? '');
                $ua = (string) ($headers['user-agent'] ?? '');
                $css = $this->store->renderStylesw($styleId, $ua);
                $this->sendAndClose($id, 200, 'OK', 'text/css; charset=utf-8', $css, $previewHeaders);
                return;
            }
            if ($method === 'GET' && $path === '/preview/raw') {
                $relPath = (string) ($query['path'] ?? '');
                $markers = !isset($query['markers']) || $query['markers'] !== '0';
                $html = $this->store->renderRawAssetPreview($relPath, $markers, studioOrigin: $studioOrigin);
                $this->sendAndClose($id, 200, 'OK', 'text/html; charset=utf-8', $html, $previewHeaders);
                return;
            }
            if ($method === 'GET' && preg_match('~^/preview/(contents|template)/(.+)$~s', $path, $m)) {
                $asset = $this->store->resolvePreviewStaticAsset($m[1], $m[2]);
                if ($asset === null) {
                    $this->sendAndClose($id, 404, 'Not Found', 'text/plain; charset=utf-8', 'Not Found');
                    return;
                }
                $bytes = @file_get_contents($asset['path']);
                if ($bytes === false) {
                    $this->sendAndClose($id, 404, 'Not Found', 'text/plain; charset=utf-8', 'Not Found');
                    return;
                }
                $this->sendAndClose($id, 200, 'OK', $asset['mime'], $bytes, $previewHeaders);
                return;
            }
            if ($method === 'GET' && preg_match('~^/preview/([^/]+)(?:/([^/]+))?$~s', $path, $m)) {
                $targetId = rawurldecode($m[1]);
                if (isset($m[2]) && $m[2] !== '') {
                    $targetId .= '/' . rawurldecode($m[2]);
                }
                $raw = !empty($query['raw']);
                $origin = "http://$host";
                $cookies = $this->parseCookieHeader($headers['cookie'] ?? '');
                $responseCookies = [];
                $device = isset($query['device']) && is_string($query['device']) ? $query['device'] : 'pc';
                $html = $this->store->renderMergedPage($targetId, $origin, rawHtml: $raw, cookies: $cookies, responseCookies: $responseCookies, studioOrigin: $studioOrigin, device: $device);
                $contentType = $raw ? 'text/plain; charset=utf-8' : 'text/html; charset=utf-8';
                $extraHeaders = $previewHeaders;
                foreach ($responseCookies as [$cName, $cVal, $maxAge]) {
                    $extraHeaders[] = sprintf('Set-Cookie: %s=%s; Max-Age=%d; Path=/preview; HttpOnly; SameSite=Lax', $cName, $cVal, $maxAge);
                }
                $this->sendAndClose($id, 200, 'OK', $contentType, $html, $extraHeaders);
                return;
            }

            $this->sendJson($id, 404, ['error' => "ルートが見つかりません: $method $path"]);
        } catch (InvalidArgumentException | JsonException $e) {
            $this->sendJson($id, 400, ['error' => $e->getMessage()]);
        } catch (RuntimeException $e) {
            $this->sendJson($id, 500, ['error' => $e->getMessage()]);
        } catch (\Throwable $e) {
            $this->sendJson($id, 500, ['error' => '内部エラー: ' . $e->getMessage()]);
        }
    }

    private function upgradeToSse(int $id): void
    {
        $sock = $this->clients[$id]['socket'];
        unset($this->clients[$id]);
        $headers = "HTTP/1.1 200 OK\r\n"
            . "Content-Type: text/event-stream; charset=utf-8\r\n"
            . "Cache-Control: no-cache\r\n"
            . "Connection: keep-alive\r\n"
            . "X-Content-Type-Options: nosniff\r\n\r\n";
        $init = "event: connected\ndata: " . json_encode(['ok' => true, 'ts' => time()]) . "\n\n";
        if (@fwrite($sock, $headers . $init) === false) {
            @fclose($sock);
            return;
        }
        $this->sseClients[$id] = $sock;
    }

    /**
     * 実行中の編集対象サイトを安全に切り替え、RuntimeState とファイル監視スナップショットを更新する。
     */
    private function switchStore(string $newSiteDir): void
    {
        $oldSiteDir = $this->store->siteDir;
        $newStore = new SiteStore($newSiteDir, $this->store->mghRoot);
        $this->store = $newStore;
        if (!\MergeHtml\Core\pathsEqual($oldSiteDir, $newStore->siteDir)) {
            RuntimeState::clear($oldSiteDir);
            RuntimeState::save($newStore->siteDir, $this->port, $this->token, getmypid() ?: 0);
        }
        $this->lastSnapshot = $this->store->snapshotWatchedFiles();
        $this->pendingChanges = null;
    }

    private function pollFiles(float $now): void
    {
        $current = $this->store->snapshotWatchedFiles();
        $configChanged = $current['config'] !== $this->lastSnapshot['config'];
        $tableChanged = $current['table'] !== $this->lastSnapshot['table'];

        $assetDiffs = [];
        foreach ($current['assets'] as $path => $sig) {
            if (($this->lastSnapshot['assets'][$path] ?? null) !== $sig) {
                $assetDiffs[$path] = true;
            }
        }
        foreach ($this->lastSnapshot['assets'] as $path => $sig) {
            if (!isset($current['assets'][$path])) {
                $assetDiffs[$path] = true;
            }
        }

        if ($configChanged || $tableChanged || $assetDiffs !== []) {
            $this->lastSnapshot = $current;
            if ($this->pendingChanges === null) {
                $this->pendingChanges = [
                    'config' => $configChanged,
                    'table' => $tableChanged,
                    'assets' => $assetDiffs,
                    'since' => $now,
                ];
            } else {
                $this->pendingChanges['config'] = $this->pendingChanges['config'] || $configChanged;
                $this->pendingChanges['table'] = $this->pendingChanges['table'] || $tableChanged;
                $this->pendingChanges['assets'] += $assetDiffs;
                $this->pendingChanges['since'] = $now;
            }
        }
    }

    private function flushPendingChanges(): void
    {
        $pending = $this->pendingChanges;
        $this->pendingChanges = null;
        if ($pending === null) {
            return;
        }
        $check = null;
        try {
            $check = $this->store->runCheck();
        } catch (\Throwable) {
            // 外部で編集中の不完全 JSON の場合は check 結果なしで通知
        }
        $ts = time();
        if ($pending['config']) {
            $this->broadcastEvent('reload:config', ['check' => $check, 'source' => 'external', 'ts' => $ts]);
        }
        if ($pending['table']) {
            $this->broadcastEvent('reload:table', ['check' => $check, 'source' => 'external', 'ts' => $ts]);
        }
        if ($pending['assets'] !== []) {
            $this->broadcastEvent('reload:asset', ['paths' => array_keys($pending['assets']), 'check' => $check, 'source' => 'external', 'ts' => $ts]);
        }
    }

    private function broadcastEvent(string $event, array $data): void
    {
        $payload = "event: $event\ndata: " . json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n\n";
        $this->broadcastRaw($payload);
    }

    private function broadcastRaw(string $chunk): void
    {
        foreach ($this->sseClients as $id => $sock) {
            $written = @fwrite($sock, $chunk);
            if ($written === false || $written === 0) {
                @fclose($sock);
                unset($this->sseClients[$id]);
            }
        }
    }

    private function decodeJsonBody(string $body): array
    {
        if (trim($body) === '') {
            return [];
        }
        $decoded = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($decoded)) {
            throw new InvalidArgumentException('JSON オブジェクトを送信してください。');
        }
        return $decoded;
    }

    private function sendJson(int $id, int $status, array $payload): void
    {
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $reason = match ($status) {
            200 => 'OK',
            400 => 'Bad Request',
            403 => 'Forbidden',
            404 => 'Not Found',
            default => 'Internal Server Error',
        };
        $this->sendAndClose($id, $status, $reason, 'application/json; charset=utf-8', (string) $json, [
            'Cache-Control: no-store',
            'X-Content-Type-Options: nosniff',
        ]);
    }

    /**
     * @param list<string> $extraHeaders
     */
    private function sendAndClose(int $id, int $status, string $reason, string $contentType, string $body, array $extraHeaders = []): void
    {
        if (!isset($this->clients[$id])) {
            return;
        }
        $sock = $this->clients[$id]['socket'];
        unset($this->clients[$id]);

        $len = strlen($body);
        $headerText = "HTTP/1.1 $status $reason\r\n"
            . "Content-Type: $contentType\r\n"
            . "Content-Length: $len\r\n"
            . "Connection: close\r\n";
        foreach ($extraHeaders as $h) {
            $headerText .= $h . "\r\n";
        }
        $headerText .= "\r\n";

        stream_set_blocking($sock, true);
        @fwrite($sock, $headerText . $body);
        @fclose($sock);
    }

    /**
     * VS Code Simple Browser（vscode-webview://）からの埋め込みを許可し、外部サイトからの埋め込みを抑止する。
     *
     * @return list<string>
     */
    private function guiSecurityHeaders(): array
    {
        $previewOrigin = $this->previewPort > 0 ? " http://127.0.0.1:{$this->previewPort}" : '';
        return [
            'Cache-Control: no-store',
            'X-Content-Type-Options: nosniff',
            'Referrer-Policy: no-referrer',
            "Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; img-src 'self'{$previewOrigin} data: https:; frame-src 'self'{$previewOrigin}; worker-src 'self' blob:",
        ];
    }

    /**
     * /api/file-raw 向けヘッダー。GUI と同一オリジン上で SVG 等のスクリプト実行・トークン窃取を防ぐため
     * 厳格な sandbox CSP を付与する。
     *
     * @return list<string>
     */
    private function rawFileSecurityHeaders(): array
    {
        return [
            'Cache-Control: no-store',
            'X-Content-Type-Options: nosniff',
            'Referrer-Policy: no-referrer',
            "Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; sandbox",
        ];
    }

    /**
     * プレビュー iframe 向けヘッダー。Simple Browser / IDE プレビュー内の入れ子 iframe を許可しつつ X-Frame-Options は送出しない。
     * 旧来のサイトスクリプト（文字列指定の setTimeout 等）もプレビュー内で動作できるよう 'unsafe-eval' を許可する。
     * GUI ポート経由で直接アクセスされた場合は sandbox（allow-same-origin なし）を付与し、トークン窃取を防止する。
     *
     * @return list<string>
     */
    private function previewSecurityHeaders(bool $forceSandbox = false): array
    {
        $csp = "default-src 'self'; script-src 'self' 'unsafe-inline' 'unsafe-eval'; style-src 'self' 'unsafe-inline'; img-src 'self' data: http: https:; object-src 'none'";
        if ($forceSandbox) {
            $csp .= '; sandbox allow-forms allow-scripts allow-popups';
        }
        return [
            'Cache-Control: no-store',
            'X-Content-Type-Options: nosniff',
            'Referrer-Policy: no-referrer',
            "Content-Security-Policy: $csp",
        ];
    }

    /**
     * HTTP Cookie ヘッダーを連想配列へ分解する。
     *
     * @return array<string, string>
     */
    private function parseCookieHeader(string $header): array
    {
        $cookies = [];
        if ($header === '') {
            return $cookies;
        }
        foreach (explode(';', $header) as $part) {
            if (!str_contains($part, '=')) {
                continue;
            }
            [$name, $value] = explode('=', $part, 2);
            $name = trim($name);
            if ($name !== '') {
                $cookies[$name] = trim($value);
            }
        }
        return $cookies;
    }
}
