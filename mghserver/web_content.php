<?php

declare(strict_types=1);

namespace MergeHtml\Server;

use DOMXPath;
use MensBeam\HTML\Parser;
use RuntimeException;
use function MergeHtml\Core\{normalizePath, pathsEqual};

/**
 * 拡張子ごとに許可する公開素材と、その Content-Type を定義する。
 */
const ASSET_TYPES = [
    'avif' => 'image/avif',
    'bmp' => 'image/bmp',
    'css' => 'text/css; charset=utf-8',
    'gif' => 'image/gif',
    'ico' => 'image/vnd.microsoft.icon',
    'jpeg' => 'image/jpeg',
    'jpg' => 'image/jpeg',
    'js' => 'text/javascript; charset=utf-8',
    'mp4' => 'video/mp4',
    'pdf' => 'application/pdf',
    'png' => 'image/png',
    'svg' => 'image/svg+xml',
    'webm' => 'video/webm',
    'webp' => 'image/webp',
    'wmv' => 'video/x-ms-wmv',
    'woff' => 'font/woff',
    'woff2' => 'font/woff2',
    'zip' => 'application/zip',
];

/**
 * 公開ページのスクリプトとスタイルの参照先を同一オリジンに制限する。
 * 既存メニューやテンプレートのため、インラインのスクリプトとスタイルは許可する。
 */
const CONTENT_SECURITY_POLICY = "default-src 'self'; script-src 'self' 'unsafe-inline'; "
    . "style-src 'self' 'unsafe-inline'; img-src 'self' data: https:; "
    . "frame-src 'none'; object-src 'none'; frame-ancestors 'none'; base-uri 'none'; form-action 'self'";

/**
 * 設定・状態ファイル・取り込み元 HTML と公開素材を分けて扱い、許可対象の素材だけを解決する。
 * 公開ディレクトリ自身および配下のシンボリックリンク、隠しパス、解決先が公開パスと一致しない素材は対象外。
 * （親世代切替リンク等の外側ディレクトリの realpath 展開は許容し、公開ディレクトリ配下の脱出を厳格に防ぐ）
 */
function publicAssetPath(string $directory, string $filename): ?string
{
    $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
    if (!isset(ASSET_TYPES[$extension]) || preg_match('~[\\\\:\x00-\x1f]~', $filename)) {
        return null;
    }
    if (is_link($directory)) {
        return null;
    }
    $baseDir = realpath($directory);
    if ($baseDir === false || !is_dir($baseDir)) {
        return null;
    }
    $path = rtrim(str_replace('\\', '/', $baseDir), '/');
    foreach (explode('/', $filename) as $part) {
        if ($part === '' || str_starts_with($part, '.') || rtrim($part, ' .') !== $part) {
            return null;
        }
        $path .= '/' . $part;
        if (is_link($path)) {
            return null;
        }
    }
    $resolved = realpath($path);
    if ($resolved === false || !pathsEqual(str_replace('\\', '/', $resolved), $path) || !is_file($resolved)) {
        return null;
    }
    return $resolved;
}

function origin(array $url): array
{
    $scheme = strtolower($url['scheme'] ?? '');
    return [$scheme, strtolower($url['host'] ?? ''), $url['port'] ?? (['http' => 80, 'https' => 443][$scheme] ?? null)];
}

/**
 * ページ内の参照を解決し、オリジン比較と CSS 切替リンクの判定に使う URL 要素を返す。
 * 相対参照は webRoot を基準にする。
 */
function resolveReference(string $url, array $base): ?array
{
    $url = str_replace(["\t", "\n", "\r", '\\'], ['', '', '', '/'], $url);
    $url = trim($url, "\x00..\x20");
    if (str_starts_with($url, '//')) {
        $url = $base['scheme'] . '://' . ltrim($url, '/');
    }
    $parts = parse_url($url);
    if ($parts === false) {
        return null;
    }
    if (isset($parts['scheme'])) {
        return $parts;
    }
    $path = $parts['path'] ?? '';
    if (!str_starts_with($path, '/')) {
        $path = rtrim($base['path'] ?? '', '/') . '/' . $path;
    }
    $parts['path'] = normalizePath($path);
    return $parts + $base;
}

/**
 * 公開時の素材ポリシーを適用し、既存テンプレートの CSS 切替リンクを更新する。
 *
 * HTML5 DOM で外部スクリプト、外部 link 要素、フレーム、埋め込み、旧検索ウィジェットを除去する。
 * 同一オリジンの旧 CSS 切替リンクはクエリとフラグメントを保持して ./stylesw に変換する。
 */
function filterPageAssets(string $html, string $webRoot): string
{
    if ($html === '') {
        return '';
    }
    $base = parse_url($webRoot);
    $siteOrigin = origin($base);
    $legacyStyle = rtrim($base['path'] ?? '', '/') . '/stylesw.cgi';
    $autoload = dirname(__DIR__) . '/vendor/autoload.php';
    if (!is_file($autoload)) {
        throw new RuntimeException('Web dependencies are missing. Run composer install --no-dev.');
    }
    require_once $autoload;

    $document = Parser::parse($html, 'UTF-8')->document;
    $elements = (new DOMXPath($document))->query(
        "//*[local-name()='script' or local-name()='iframe' or local-name()='object'"
            . " or (local-name()='div' and @id='cse') or local-name()='embed' or local-name()='frame' or local-name()='link']"
    );
    $changed = false;
    foreach ($elements as $element) {
        $name = strtolower($element->localName);
        if ($name === 'script' || $name === 'link') {
            $url = $element->getAttribute($name === 'script' ? 'src' : 'href');
            $reference = resolveReference($url, $base);
            $external = $url !== '' && ($reference === null || origin($reference) !== $siteOrigin);
            if ($name === 'script') {
                if (!$external && !str_contains($element->textContent, 'google.search.CustomSearchControl')) {
                    continue;
                }
            } elseif (!$external) {
                if ($url !== '' && normalizePath($reference['path'] ?? '/') === $legacyStyle) {
                    $target = './stylesw';
                    if (isset($reference['query'])) {
                        $target .= '?' . $reference['query'];
                    }
                    if (isset($reference['fragment'])) {
                        $target .= '#' . $reference['fragment'];
                    }
                    $element->setAttribute('href', $target);
                    $changed = true;
                }
                continue;
            }
        }
        $element->remove();
        $changed = true;
    }
    if (!$changed && !preg_match('~<frame\b~i', $html)) {
        return $html;
    }
    $filtered = Parser::serialize($document);
    // 旧 DOCTYPE 宣言を保持し、ブラウザーの描画モードを維持する。
    if (preg_match('~^\s*(<!DOCTYPE\s+[^>]*>)~i', $html, $doctype)) {
        $filtered = preg_replace_callback('~^<!DOCTYPE\s+[^>]*>~i', static fn(): string => $doctype[1], $filtered, 1);
    }
    return $filtered;
}
