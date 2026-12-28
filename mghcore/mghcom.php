<?php

declare(strict_types=1);

namespace MergeHtml\Core;

use RuntimeException;

/**
 * 文字列の前後の半角空白と引用符を取り除く。
 * 最初のエスケープ済み二重引用符を、二重引用符 1 字に置き換える。
 */
function trimTagValue(string $value): string
{
    $value = trim($value, ' ');
    if (strlen($value) >= 2) {
        $first = $value[0];
        $last = $value[strlen($value) - 1];
        if (($first === '"' && $last === '"') || ($first === "'" && $last === "'")) {
            $value = substr($value, 1, -1);
        }
    }
    $quote = strpos($value, '\"');
    return $quote === false ? $value : substr_replace($value, '"', $quote, 2);
}

/**
 * 値を文字列にし、HTML 本文用にアンパサンドと山括弧をエスケープする。
 */
function escapeText(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * HTML 属性用に、アンパサンド、山括弧、引用符をエスケープする。
 */
function escapeAttribute(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * ナビゲーション・リンク先 URL から危険なスキーム（javascript: / vbscript: / data:）を除外する。
 * 未展開の mgh: タグはそのまま保持する。
 */
function sanitizeNavigationUrl(string $url): string
{
    $trimmed = trim($url);
    if ($trimmed === '' || preg_match('~<!--\s*mgh:~i', $trimmed)) {
        return $url;
    }
    $compact = preg_replace('~[\x00-\x20]+~', '', $trimmed) ?? $trimmed;
    if (preg_match('~^(?:javascript|vbscript|data):~i', $compact)) {
        return '';
    }
    return $url;
}

/**
 * UTF-8 を検証し、改行を LF に揃えてファイル全体を返す。
 */
function readUtf8(string $path): string
{
    $text = @file_get_contents($path);
    if ($text === false) {
        throw new RuntimeException("Could not read file: $path");
    }
    if (!preg_match('//u', $text)) {
        throw new RuntimeException("File is not valid UTF-8: $path");
    }
    return str_replace(["\r\n", "\r"], "\n", $text);
}

/**
 * UTF-8 のファイルを読み、改行を含む行のリストを返す。
 *
 * mgh-st:COMMENT から mgh-ed:COMMENT までの行を除く。
 * ファイルが見つからない場合は空のリストを返す。
 *
 * @return list<string>
 */
function readLines(string $path): array
{
    if (!is_file($path)) {
        return [];
    }
    $lines = preg_split('~(?<=\n)~', readUtf8($path), -1, PREG_SPLIT_NO_EMPTY);
    $output = [];
    $comment = false;
    foreach ($lines as $line) {
        if (preg_match('~<!--\s*mgh-st:COMMENT\s*-->~i', $line)) {
            $comment = true;
        }
        if (!$comment) {
            $output[] = $line;
        }
        if (preg_match('~<!--\s*mgh-ed:COMMENT\s*-->~i', $line)) {
            $comment = false;
        }
    }
    return $output;
}

/**
 * 区切り文字を / に揃え、. と .. を整理する。ドライブや共有ディレクトリのルートは保持する。
 */
function normalizePath(string $path): string
{
    $path = str_replace('\\', '/', $path);
    $prefix = '';
    if (preg_match('~^(?:[a-z]:/|//[^/]+/[^/]+/?|/)~i', $path, $match)) {
        $prefix = rtrim($match[0], '/') . '/';
        $path = substr($path, strlen($match[0]));
    }
    $parts = [];
    foreach (explode('/', $path) as $part) {
        if ($part === '' || $part === '.') {
            continue;
        }
        if ($part === '..' && end($parts) !== false && end($parts) !== '..') {
            array_pop($parts);
        } elseif ($part !== '..' || $prefix === '') {
            $parts[] = $part;
        }
    }
    return $prefix . implode('/', $parts) ?: '.';
}

/**
 * 基準パスまたは URL に相対参照を結合し、区切り文字を正規化する。
 *
 * $baseIsFile が true なら $base の末尾をファイル名として取り除く。
 * 絶対パスやスキーム付き URL は、それ自体を参照先として使う。
 */
function absolutePath(string $base, string $value, bool $baseIsFile = false): string
{
    $base = str_replace('\\', '/', $base);
    $value = str_replace('\\', '/', $value);
    if (preg_match('~^(?:/|[a-z][a-z0-9+.-]*:)~i', $value)) {
        return $value;
    }
    if (preg_match('~^([a-z][a-z0-9+.-]*://[^/]+)(.*)$~i', $base, $match)) {
        $directory = $match[2] ?: '/';
        if ($baseIsFile) {
            $directory = dirname($directory);
        }
        return $match[1] . normalizePath(rtrim($directory, '/') . '/' . $value);
    }
    $directory = $baseIsFile ? dirname($base) : $base;
    return normalizePath(rtrim($directory, '/') . '/' . $value);
}

/**
 * 参照先を $current からの相対表記に変換し、変換できなければ元の表記を返す。
 */
function relativePath(string $value, string $current): string
{
    if (!str_contains($value, '://') && !str_contains($current, '://')) {
        preg_match('~^[a-z]:|^//[^/]+/[^/]+~i', $value, $valueDrive);
        preg_match('~^[a-z]:|^//[^/]+/[^/]+~i', $current, $currentDrive);
        if (strcasecmp($valueDrive[0] ?? '', $currentDrive[0] ?? '') !== 0) {
            return $value;
        }
        $target = explode('/', trim($value, '/'));
        $base = explode('/', trim($current, '/'));
        $common = 0;
        while (
            isset($target[$common], $base[$common])
            && pathsEqual($target[$common], $base[$common])
        ) {
            ++$common;
        }
        $relative = str_repeat('../', count($base) - $common) . implode('/', array_slice($target, $common));
        $relative = rtrim($relative, '/') ?: '.';
        return str_starts_with($relative, '.') ? $relative : './' . $relative;
    }
    $parent = substr($current, 0, strrpos($current, '/') ?: 0);
    if (str_starts_with($value, $current . '/')) {
        return '.' . substr($value, strlen($current));
    }
    if (str_starts_with($value, $parent . '/')) {
        return '..' . substr($value, strlen($parent));
    }
    return $value;
}

/**
 * ファイルシステム上の絶対パスを解決する。
 * 未作成のファイルや出力先は、存在する親ディレクトリからパスを組み立てる。
 */
function canonicalPath(string $path): string
{
    $resolved = realpath($path);
    if ($resolved !== false) {
        return str_replace('\\', '/', $resolved);
    }
    $absolute = absolutePath((string) getcwd(), $path);
    $parent = dirname($absolute);
    if ($parent !== $absolute && !pathsEqual(rtrim($parent, '/'), rtrim($absolute, '/'))) {
        return normalizePath(rtrim(canonicalPath($parent), '/') . '/' . basename($absolute));
    }
    return normalizePath($absolute);
}

function pathsEqual(string $left, string $right): bool
{
    return PHP_OS_FAMILY === 'Windows' ? strcasecmp($left, $right) === 0 : $left === $right;
}

/**
 * パスが指定ディレクトリと同じか、その配下にあるかを確認する。
 */
function pathWithin(string $path, string $directory): bool
{
    $prefix = rtrim($directory, '/') . '/';
    return pathsEqual($path, $directory) || pathsEqual(substr($path, 0, strlen($prefix)), $prefix);
}

/**
 * グループやコンテンツなどの定義をキーの値で検索する。
 * 最初に一致したレコードを返す。対象がなければ空の配列を返す。
 */
function findRow(array $table, string $field, ?string $value): array
{
    if ($value === null) {
        return [];
    }
    foreach ($table as $row) {
        if (($row[$field] ?? null) === $value) {
            return $row;
        }
    }
    return [];
}

/**
 * "[pageid]/[contentid]" または "[pageid]" 形式のターゲット指定を分解して返す。
 *
 * @return array{0: string, 1: ?string}
 */
function parseTargetId(string $target): array
{
    $trimmed = trim($target);
    if ($trimmed === '') {
        return ['', null];
    }
    if (str_contains($trimmed, '/')) {
        [$pageId, $contentId] = explode('/', $trimmed, 2);
        $pageId = trim($pageId);
        $contentId = trim($contentId);
        return [$pageId, $contentId !== '' ? $contentId : null];
    }
    return [$trimmed, null];
}

/**
 * ページ定義の contents ハッシュから既定の contentid を返す。
 * default: true が指定されたキーを優先し、未指定時は先頭キーを返す。
 */
function defaultContentId(array $page): ?string
{
    $contents = $page['contents'] ?? null;
    if (!is_array($contents) || $contents === []) {
        return null;
    }
    foreach ($contents as $cid => $entry) {
        if (is_array($entry) && ($entry['default'] ?? false) === true) {
            return (string) $cid;
        }
    }
    $first = array_key_first($contents);
    return $first !== null ? (string) $first : null;
}

/**
 * 指定ページが特定の contentid を持つか判定する。
 */
function pageHasContentId(array $page, string $contentId): bool
{
    return $contentId !== ''
        && isset($page['contents'])
        && is_array($page['contents'])
        && array_key_exists($contentId, $page['contents'])
        && is_array($page['contents'][$contentId]);
}

/**
 * ページ定義から指定または既定のコンテンツを解決し、ページ属性とマージしたフラット配列を返す。
 * 明示指定された contentid が存在しない場合、または contents が空の場合は空配列を返す。
 */
function resolvePageContent(array $page, ?string $explicitContentId = null, ?string $preferredContentId = null): array
{
    $contents = $page['contents'] ?? null;
    if (!is_array($contents) || $contents === []) {
        return [];
    }

    if ($explicitContentId !== null && $explicitContentId !== '') {
        if (!pageHasContentId($page, $explicitContentId)) {
            return [];
        }
        $resolvedCid = $explicitContentId;
    } elseif ($preferredContentId !== null && $preferredContentId !== '' && pageHasContentId($page, $preferredContentId)) {
        $resolvedCid = $preferredContentId;
    } else {
        $resolvedCid = defaultContentId($page);
        if ($resolvedCid === null || !isset($contents[$resolvedCid]) || !is_array($contents[$resolvedCid])) {
            return [];
        }
    }

    $entry = $contents[$resolvedCid];
    $merged = $page;
    unset($merged['contents']);
    foreach ($entry as $k => $v) {
        if ($k === 'option' && is_array($v) && isset($merged['option']) && is_array($merged['option'])) {
            $merged['option'] = array_merge($merged['option'], $v);
        } else {
            $merged[$k] = $v;
        }
    }
    $merged['pageid'] = (string) ($page['pageid'] ?? '');
    $merged['contentid'] = $resolvedCid;
    $merged['groupid'] = (string) ($page['groupid'] ?? '');
    $entryTemplate = isset($entry['template']) && is_string($entry['template']) ? trim($entry['template']) : '';
    $merged['template'] = $entryTemplate !== '' ? $entryTemplate : (string) ($page['template'] ?? '');
    return $merged;
}

/**
 * グループ定義から指定 contentid（またはフォールバック）に対応する属性を解決し、
 * グループ共通属性とマージしたフラット配列を返す。
 *
 * - contents が未定義または空配列の場合は $group をそのまま返す（後方互換）。
 * - preferredContentId に一致するキーがあればそのエントリをマージする。
 * - 一致キーがなくトップレベルに caption があればトップレベルを優先し、
 *   トップレベルにもなければ contents の先頭エントリをフォールバックとしてマージする。
 */
function resolveGroupContent(array $group, ?string $preferredContentId = null): array
{
    $contents = $group['contents'] ?? null;
    if (!is_array($contents) || $contents === []) {
        return $group;
    }

    $entry = null;
    if ($preferredContentId !== null && $preferredContentId !== '' && array_key_exists($preferredContentId, $contents) && is_array($contents[$preferredContentId])) {
        $entry = $contents[$preferredContentId];
    } elseif (!array_key_exists('caption', $group) || (string) $group['caption'] === '') {
        $firstKey = array_key_first($contents);
        if ($firstKey !== null && is_array($contents[$firstKey])) {
            $entry = $contents[$firstKey];
        }
    }

    $merged = $group;
    unset($merged['contents']);
    if ($entry !== null) {
        foreach ($entry as $k => $v) {
            if ($k === 'level' || $k === 'parent' || $k === 'groupid') {
                continue;
            }
            if ($k === 'option' && is_array($v) && isset($merged['option']) && is_array($merged['option'])) {
                $merged['option'] = array_merge($merged['option'], $v);
            } else {
                $merged[$k] = $v;
            }
        }
    }
    return $merged;
}

/**
 * 親グループを最大 100 件たどり、取得できたグループを上位から順に返す。
 * 未登録の親や、すでにたどった ID に到達した時点で探索を終える。
 */
function groupRoute(array $groups, ?string $groupId): array
{
    $route = [];
    $seen = [];
    while ($groupId !== null && $groupId !== '' && count($route) < 100 && !isset($seen[$groupId])) {
        $row = findRow($groups, 'groupid', $groupId);
        if (!$row) {
            break;
        }
        $route[] = $row;
        $seen[$groupId] = true;
        $groupId = $row['parent'] ?? null;
    }
    return array_reverse($route);
}

function ensureDirectory(string $path): void
{
    if (!is_dir($path) && !@mkdir($path, 0777, true) && !is_dir($path)) {
        throw new RuntimeException("Could not create directory: $path");
    }
}

/**
 * 必要な親ディレクトリを作り、ファイル全体を UTF-8 の文字列で書き換える。
 */
function writeText(string $path, string $text): void
{
    replaceFile($path, static fn(string $temporary): bool =>
    @file_put_contents($temporary, $text) === strlen($text));
}

/**
 * 読み取り側が更新前後の完成したファイルを参照できるよう、書き込みやコピーは
 * 対象と同じディレクトリの一時ファイルで行い、完了後に差し替える。
 *
 * @param callable(string): bool $write 一時ファイルへの書き込みが成功したら true を返す。
 */
function replaceFile(string $path, callable $write): void
{
    $directory = dirname($path);
    ensureDirectory($directory);
    $temporary = @tempnam($directory, '.mgh-');
    if ($temporary === false) {
        throw new RuntimeException("Could not create temporary file for: $path");
    }
    try {
        if (!pathsEqual(canonicalPath(dirname($temporary)), canonicalPath($directory)) || !$write($temporary)) {
            throw new RuntimeException("Could not write file: $path");
        }
        if (PHP_OS_FAMILY !== 'Windows') {
            $permissions = @fileperms($path);
            $mode = $permissions === false ? 0666 & ~umask() : $permissions & 0777;
            if (!@chmod($temporary, $mode)) {
                throw new RuntimeException("Could not set file permissions: $path");
            }
        }
        if (!@rename($temporary, $path)) {
            throw new RuntimeException("Could not replace file: $path");
        }
    } finally {
        if (is_file($temporary)) {
            unlink($temporary);
        }
    }
}

function appendText(string $path, string $text): void
{
    ensureDirectory(dirname($path));
    if (@file_put_contents($path, $text, FILE_APPEND) !== strlen($text)) {
        throw new RuntimeException("Could not append to file: $path");
    }
}

/**
 * PHP 版では名前付きのファイルを flock() で排他ロックする。
 *
 * ロック取得後に $callback を実行し、その戻り値を返す。取得できなければ null を返す。
 * lockWaitTime の間隔で、lockRetryCount と lockTimeOut の範囲内で再試行する。
 * ロックファイルは再利用し、ファイルを閉じると例外時もロックが解放される。
 */
function withLock(array $config, string $name, callable $callback): mixed
{
    $directory = $config['lockFilePath'];
    ensureDirectory($directory);
    $lock = @fopen("$directory/$name.lock", 'c');
    if ($lock === false) {
        throw new RuntimeException("Could not open lock: $name");
    }
    try {
        $deadline = hrtime(true) + (float) $config['lockTimeOut'] * 1000000000;
        for ($attempt = 0; $attempt <= (int) $config['lockRetryCount']; ++$attempt) {
            if (flock($lock, LOCK_EX | LOCK_NB)) {
                return $callback();
            }
            $remaining = ($deadline - hrtime(true)) / 1000000000;
            if ($remaining <= 0 || $attempt === (int) $config['lockRetryCount']) {
                break;
            }
            usleep((int) (min($remaining, (float) $config['lockWaitTime']) * 1000000));
        }
        return null;
    } finally {
        fclose($lock);
    }
}

/**
 * 設定で有効になっている診断ログに時刻、アクセス元、メッセージを追記する。
 * 排他ロック取得後に処理し、既存ログが設定サイズを超えた場合は拡張子を保ったまま退避する。
 */
function writeLog(MergeContext $context, string $message): void
{
    $file = $context->config['logFile'] ?? '';
    if (!$context->writeState || $file === '') {
        return;
    }
    withLock($context->config, 'writelog', static function () use ($context, $message, $file): void {
        clearstatcache(true, $file);
        if (is_file($file) && filesize($file) > $context->config['logFileMaxSize']) {
            $parts = pathinfo($file);
            $backup = $parts['dirname'] . '/' . $parts['filename'] . '.old.' . ($parts['extension'] ?? 'cgi');
            if (!@rename($file, $backup)) {
                throw new RuntimeException("Could not rotate file: $file");
            }
        }
        $rawAddress = $context->local ? 'localhost' : ($context->address ?: 'unknown');
        $address = preg_replace('~[\r\n,]+~', '', $rawAddress) ?? 'unknown';
        $safeMessage = preg_replace('~[\r\n]+~', ' ', $message) ?? $message;
        appendText($file, ';# ' . date('Y/m/d H:i:s') . ",$address,$safeMessage\n");
    });
}

/**
 * 設定 JSON の正規表現を、UTF-8 モードの PCRE2 パターンとして使う。
 */
function configuredRegex(string $expression): string
{
    return "\x1f" . $expression . "\x1fu";
}

/**
 * 同梱の Merge HTML メインロゴ SVG の絶対パスを返す。
 */
function defaultLogoSvgPath(): string
{
    return canonicalPath(__DIR__ . '/assets/logo.svg');
}

/**
 * HTML またはサイトルートに独自のファビコンが設定されているかを判定する。
 */
function hasSiteFavicon(string $html, ?string $assetRoot = null): bool
{
    if (preg_match('~<link\b[^>]*\brel\s*=\s*(?:"[^"]*\bicon\b[^"]*"|\x27[^\x27]*\bicon\b[^\x27]*\x27|[^\s>]*\bicon\b[^\s>]*)~i', $html)) {
        return true;
    }
    if ($assetRoot !== null && $assetRoot !== '') {
        $root = rtrim(str_replace('\\', '/', $assetRoot), '/');
        foreach (['favicon.ico', 'favicon.svg', 'favicon.png'] as $name) {
            if (is_file("$root/$name")) {
                return true;
            }
        }
    }
    return false;
}

/**
 * サイトにファビコンが未設定の場合、</head> 直前にファビコンタグを挿入する。
 * HTML 内に既存の <link rel="icon"> がある場合は変更しない。
 * サイトルートに favicon.svg / favicon.ico / favicon.png が配置されている場合はそれを優先する。
 */
function injectDefaultFavicon(string $html, string $href, ?string $assetRoot = null): string
{
    if ($html === '' || preg_match('~<link\b[^>]*\brel\s*=\s*(?:"[^"]*\bicon\b[^"]*"|\x27[^\x27]*\bicon\b[^\x27]*\x27|[^\s>]*\bicon\b[^\s>]*)~i', $html)) {
        return $html;
    }
    $type = 'image/svg+xml';
    $targetHref = $href;
    if ($assetRoot !== null && $assetRoot !== '') {
        $root = rtrim(str_replace('\\', '/', $assetRoot), '/');
        $siteIcons = [
            'favicon.svg' => 'image/svg+xml',
            'favicon.png' => 'image/png',
            'favicon.ico' => 'image/x-icon',
        ];
        foreach ($siteIcons as $name => $mime) {
            $path = "$root/$name";
            if (!is_file($path) || is_link($path)) {
                continue;
            }
            $type = $mime;
            if (str_starts_with($href, 'data:')) {
                if ($name === 'favicon.svg') {
                    $svg = trim(preg_replace('~\s+~', ' ', readUtf8($path)) ?? '');
                    $targetHref = $svg === '' ? $href : 'data:image/svg+xml;charset=utf-8,' . rawurlencode($svg);
                } else {
                    $bin = @file_get_contents($path);
                    $targetHref = $bin === false ? $href : "data:$mime;base64," . base64_encode($bin);
                }
            } else {
                $targetHref = "./$name";
            }
            break;
        }
    }
    $tag = '<link rel="icon" type="' . $type . '" href="' . escapeAttribute($targetHref) . '">';
    if (preg_match('~</head>~i', $html)) {
        return preg_replace('~</head>~i', "  $tag\n</head>", $html, 1) ?? $html;
    }
    return $html;
}

/**
 * 静的 HTML 出力向けに Merge HTML メインロゴの data URI を返す。
 */
function defaultFaviconDataUri(): string
{
    static $uri = null;
    if ($uri === null) {
        $path = defaultLogoSvgPath();
        $svg = is_file($path) ? trim(preg_replace('~\s+~', ' ', readUtf8($path)) ?? '') : '';
        $uri = $svg === '' ? '' : 'data:image/svg+xml;charset=utf-8,' . rawurlencode($svg);
    }
    return $uri;
}

/**
 * サイト独自の同名 CSS が読み込まれていない場合のみ、コア既定のスタイルシートを
 * <head> 内の既存 stylesheet より前（サイト独自 style.css で上書き可能な位置）へ自動挿入する。
 */
function injectCoreStylesheet(string $html, string $coreHref, string $customLinkPattern): string
{
    $searchScope = preg_match('~<head\b[^>]*>.*?</head>~is', $html, $headMatch) === 1
        ? $headMatch[0]
        : $html;
    $coreLinkPattern = '~<link\b[^>]*href\s*=\s*["\']' . preg_quote($coreHref, '~') . '(?:\?[^"\']*)?["\']~i';
    if (preg_match($coreLinkPattern, $searchScope) === 1 || preg_match($customLinkPattern, $searchScope) === 1) {
        return $html;
    }
    $tag = '<link rel="stylesheet" href="' . escapeAttribute($coreHref) . '">';
    if (preg_match('~<link\b[^>]*rel\s*=\s*["\']?stylesheet["\']?[^>]*>~i', $html)) {
        return preg_replace('~(<link\b[^>]*rel\s*=\s*["\']?stylesheet["\']?[^>]*>)~i', $tag . "\n  $1", $html, 1) ?? $html;
    }
    if (preg_match('~</head>~i', $html)) {
        return preg_replace('~</head>~i', "  $tag\n</head>", $html, 1) ?? $html;
    }
    return $html;
}

/**
 * デバイス指定文字列を 'pc' | 'tablet' | 'mobile' に正規化する。
 */
function normalizeDevice(string $raw): string
{
    $v = strtolower(trim($raw));
    return match ($v) {
        'mobile', 'sp', 'phone', 'smartphone' => 'mobile',
        'tablet', 'tab', 'pad' => 'tablet',
        default => 'pc',
    };
}

/**
 * リクエスト情報から表示対象デバイス ('pc' | 'tablet' | 'mobile') を判定する。
 * 優先順位: ?device= クエリ → mgh_device Cookie → Sec-CH-UA-Mobile / User-Agent。
 */
function detectDevice(
    array $requestValues = [],
    array $cookies = [],
    string $userAgent = '',
    string $chMobile = ''
): string {
    if (isset($requestValues['device'])) {
        $raw = is_array($requestValues['device']) ? end($requestValues['device']) : $requestValues['device'];
        if (is_string($raw) && trim($raw) !== '') {
            return normalizeDevice($raw);
        }
    }
    if (isset($cookies['mgh_device']) && is_string($cookies['mgh_device']) && trim($cookies['mgh_device']) !== '') {
        return normalizeDevice($cookies['mgh_device']);
    }
    if (trim($chMobile) === '?1') {
        return 'mobile';
    }
    $ua = strtolower($userAgent);
    if ($ua !== '') {
        if (str_contains($ua, 'ipad') || str_contains($ua, 'tablet') || str_contains($ua, 'kindle') || str_contains($ua, 'silk') || str_contains($ua, 'playbook')) {
            return 'tablet';
        }
        if (str_contains($ua, 'android') && !str_contains($ua, 'mobile')) {
            return 'tablet';
        }
        if (preg_match('~iphone|ipod|android.*mobile|windows phone|blackberry|opera mini|mobile~', $ua) === 1) {
            return 'mobile';
        }
    }
    return 'pc';
}

/**
 * device / hide 属性のカンマ区切り文字列をデバイス配列に変換する。
 *
 * @return list<string>
 */
function parseDeviceList(string $spec): array
{
    $out = [];
    foreach (explode(',', strtolower($spec)) as $part) {
        $trimmed = trim($part);
        if ($trimmed === '') {
            continue;
        }
        if ($trimmed === 'all') {
            return ['pc', 'tablet', 'mobile'];
        }
        $norm = normalizeDevice($trimmed);
        if (!in_array($norm, $out, true)) {
            $out[] = $norm;
        }
    }
    return $out;
}

/**
 * タグ属性の device / hide から非表示制御 CSS クラス一覧を返す。
 */
function responsiveVisibilityClasses(array $options): string
{
    $hidden = [];
    if (isset($options['device']) && trim((string) $options['device']) !== '') {
        $allowed = parseDeviceList((string) $options['device']);
        foreach (['pc', 'tablet', 'mobile'] as $d) {
            if (!in_array($d, $allowed, true)) {
                $hidden[$d] = true;
            }
        }
    }
    if (isset($options['hide']) && trim((string) $options['hide']) !== '') {
        foreach (parseDeviceList((string) $options['hide']) as $d) {
            $hidden[$d] = true;
        }
    }
    $classes = [];
    foreach (['pc', 'tablet', 'mobile'] as $d) {
        if (isset($hidden[$d])) {
            $classes[] = 'mgh-hide-' . $d;
        }
    }
    return implode(' ', $classes);
}

/**
 * device / hide 属性が指定されている場合に、出力 HTML をレスポンシブ非表示制御クラス付き要素で囲む。
 */
function wrapWithDeviceVisibility(string $html, array $options, string $wrapperTag = 'div'): string
{
    if ($html === '') {
        return '';
    }
    $classes = responsiveVisibilityClasses($options);
    if ($classes === '') {
        return $html;
    }
    $tag = strtolower($wrapperTag) === 'span' ? 'span' : 'div';
    return '<' . $tag . ' class="' . escapeAttribute($classes) . '">' . $html . '</' . $tag . '>';
}

/**
 * レスポンシブ機能有効時、mghsite.json の閾値（tabletMaxWidth / mobileMaxWidth）に応じた
 * 共通表示制御 CSS を <head> 内に 1 度だけ自動挿入する。
 */
function injectResponsiveStyles(string $html, array $config): string
{
    if (!($config['responsiveEnabled'] ?? true)) {
        return $html;
    }
    if (str_contains($html, 'data-mgh-responsive-css="1"')) {
        return $html;
    }
    $mobileMax = (int) ($config['mobileMaxWidth'] ?? DEFAULT_MOBILE_MAX_WIDTH);
    $tabletMax = (int) ($config['tabletMaxWidth'] ?? DEFAULT_TABLET_MAX_WIDTH);
    if ($mobileMax <= 0) {
        $mobileMax = DEFAULT_MOBILE_MAX_WIDTH;
    }
    if ($tabletMax <= $mobileMax) {
        $tabletMax = max(DEFAULT_TABLET_MAX_WIDTH, $mobileMax + 1);
    }
    $tabletMin = $mobileMax + 1;
    $pcMin = $tabletMax + 1;

    $css = <<<CSS
.mgh-mobile-fullwidth{box-sizing:border-box}
.mgh-hamburger-bar,.mgh-hamburger-btn,.mgh-expander-btn,.mgh-search-toggle-btn{display:none}
.mgh-banner-stack{display:flex;flex-direction:column;gap:8px}
.mgh-banner-stack .mgh-banner-item{display:block}
@media (min-width: {$pcMin}px){
  .mgh-hide-pc{display:none !important}
  .mgh-selector-tablet,.mgh-selector-mobile{display:none !important}
  .mgh-banner-tablet,.mgh-banner-mobile{display:none !important}
  .mgh-report-tablet,.mgh-report-mobile{display:none !important}
}
@media (min-width: {$tabletMin}px) and (max-width: {$tabletMax}px){
  .mgh-hide-tablet{display:none !important}
  .mgh-selector-has-tablet .mgh-selector-pc,.mgh-selector-mobile{display:none !important}
  .mgh-selector-has-tablet .mgh-selector-tablet{display:inline-block !important}
  .mgh-banner-has-tablet .mgh-banner-pc,.mgh-banner-mobile{display:none !important}
  .mgh-banner-has-tablet .mgh-banner-tablet{display:block !important}
  .mgh-report-has-tablet .mgh-report-pc,.mgh-report-mobile{display:none !important}
  .mgh-report-has-tablet .mgh-report-tablet{display:block !important}
  .mgh-menu-bar-tablet-hidden{display:none !important}
  .mgh-menu-bar-tablet-scroll{overflow-x:auto;-webkit-overflow-scrolling:touch}
  .mgh-menu-bar-tablet-hamburger .mgh-hamburger-bar{display:flex !important}
  .mgh-menu-bar-tablet-hamburger .mgh-hamburger-btn{display:inline-flex !important}
  .mgh-menu-bar-tablet-hamburger:not(.mgh-is-open) > .mgh-menu-bar-body{display:none !important}
  .mgh-menu-group-tablet-hidden,.mgh-menu-content-tablet-hidden,.mgh-menu-route-tablet-hidden,.mgh-menu-page-tablet-hidden{display:none !important}
  .mgh-menu-group-tablet-expander .mgh-expander-btn,.mgh-menu-content-tablet-expander .mgh-expander-btn{display:flex !important}
  .mgh-menu-group-tablet-expander:not(.mgh-is-open) > .mgh-expander-body,.mgh-menu-content-tablet-expander:not(.mgh-is-open) > .mgh-expander-body{display:none !important}
  .mgh-menu-route-tablet-scroll{overflow-x:auto;white-space:nowrap;-webkit-overflow-scrolling:touch}
  .mgh-menu-route-tablet-compact td.menu{font-size:0.78rem;padding:2px 3px}
  .mgh-menu-page-tablet-compact table.menu{font-size:0.8rem}
  .mgh-search-tablet-hidden{display:none !important}
  .mgh-search-tablet-compact .mgh-search-box-input{max-width:140px;font-size:0.85rem}
  .mgh-search-tablet-toggle .mgh-search-toggle-btn{display:inline-flex !important}
  .mgh-search-tablet-toggle:not(.mgh-is-open) .mgh-search-box-form{display:none !important}
}
@media (max-width: {$mobileMax}px){
  .mgh-hide-mobile{display:none !important}
  .mgh-selector-has-mobile .mgh-selector-pc,.mgh-selector-tablet{display:none !important}
  .mgh-selector-has-mobile .mgh-selector-mobile{display:inline-block !important}
  .mgh-banner-has-mobile .mgh-banner-pc,.mgh-banner-tablet{display:none !important}
  .mgh-banner-has-mobile .mgh-banner-mobile{display:block !important}
  .mgh-report-has-mobile .mgh-report-pc,.mgh-report-tablet{display:none !important}
  .mgh-report-has-mobile .mgh-report-mobile{display:block !important}
  .mgh-menu-bar-mobile-hidden{display:none !important}
  .mgh-menu-bar-mobile-scroll{overflow-x:auto;-webkit-overflow-scrolling:touch}
  .mgh-menu-bar-mobile-hamburger .mgh-hamburger-bar{display:flex !important}
  .mgh-menu-bar-mobile-hamburger .mgh-hamburger-btn{display:inline-flex !important}
  .mgh-menu-bar-mobile-hamburger:not(.mgh-is-open) > .mgh-menu-bar-body{display:none !important}
  .mgh-menu-group-mobile-hidden,.mgh-menu-content-mobile-hidden,.mgh-menu-route-mobile-hidden,.mgh-menu-page-mobile-hidden{display:none !important}
  .mgh-menu-group-mobile-expander .mgh-expander-btn,.mgh-menu-content-mobile-expander .mgh-expander-btn{display:flex !important}
  .mgh-menu-group-mobile-expander:not(.mgh-is-open) > .mgh-expander-body,.mgh-menu-content-mobile-expander:not(.mgh-is-open) > .mgh-expander-body{display:none !important}
  .mgh-menu-route-mobile-scroll{overflow-x:auto;white-space:nowrap;-webkit-overflow-scrolling:touch}
  .mgh-menu-route-mobile-compact td.menu{font-size:0.75rem;padding:2px 2px}
  .mgh-menu-page-mobile-compact table.menu{font-size:0.78rem}
  .mgh-search-mobile-hidden{display:none !important}
  .mgh-search-mobile-compact .mgh-search-box-input{max-width:120px;font-size:0.85rem}
  .mgh-search-mobile-toggle .mgh-search-toggle-btn{display:inline-flex !important}
  .mgh-search-mobile-toggle:not(.mgh-is-open) .mgh-search-box-form{display:none !important}
  .mgh-mobile-fullwidth{width:100% !important;max-width:100% !important}
}
CSS;

    $styleTag = '<style data-mgh-responsive-css="1">' . "\n" . $css . "\n</style>";
    if (preg_match('~</head>~i', $html)) {
        return preg_replace('~</head>~i', "  $styleTag\n</head>", $html, 1) ?? $html;
    }
    return $styleTag . "\n" . $html;
}
