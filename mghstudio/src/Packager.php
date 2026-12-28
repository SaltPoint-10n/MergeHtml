<?php

declare(strict_types=1);

namespace MergeHtml\Studio;

use RuntimeException;

/**
 * サイトパッケージ（conf / contents / template / runtime）の初期化・ZIP パッケージ化・展開を行う。
 * PHP 標準の zlib 拡張のみで標準 ZIP（Deflate / Store・UTF-8 ファイル名対応）を読み書きする。
 */
final class Packager
{
    private const DEFAULT_DIRS = ['conf', 'contents', 'template'];
    private const MAX_UNPACK_ENTRIES = 5000;
    private const MAX_UNPACK_FILE_BYTES = 20 * 1024 * 1024;
    private const MAX_UNPACK_TOTAL_BYTES = 100 * 1024 * 1024;
    private const WINDOWS_RESERVED = [
        'CON', 'PRN', 'AUX', 'NUL',
        'COM1', 'COM2', 'COM3', 'COM4', 'COM5', 'COM6', 'COM7', 'COM8', 'COM9',
        'LPT1', 'LPT2', 'LPT3', 'LPT4', 'LPT5', 'LPT6', 'LPT7', 'LPT8', 'LPT9',
    ];

    /**
     * 最小構成のサイトパッケージを新規作成する。
     *
     * @return list<string> 作成した相対ファイルパス一覧
     */
    public static function initSite(string $siteDir): array
    {
        $siteDir = rtrim(str_replace('\\', '/', $siteDir), '/');
        if ($siteDir === '') {
            throw new RuntimeException('サイトディレクトリを指定してください。');
        }
        if (is_file($siteDir . '/conf/mghsite.json') || is_file($siteDir . '/conf/mghconfig.json')) {
            throw new RuntimeException("既にサイトパッケージが存在します: $siteDir/conf/mghsite.json");
        }

        $siteSlug = basename($siteDir);
        $endpoint = ($siteSlug !== '' && $siteSlug !== '.' && $siteSlug !== '..') ? '/' . $siteSlug : '';

        $siteConfig = [
            'configVer' => '2.1.0',
            'site' => [
                'endpoint' => $endpoint,
                'topPage' => '/index.html',
                'docRoot' => '..',
                'webAssetRoot' => '',
                'tableFile' => 'mghtable.json',
                'template' => './template/default',
                'templateTablet' => '',
                'templateMobile' => '',
                'defaultTitle' => 'サンプルサイト',
                'docTypeRule' => '^<!DOCTYPE html>$',
                'writeState' => true,
            ],
            'responsive' => [
                'enabled' => true,
                'tabletMaxWidth' => 1024,
                'mobileMaxWidth' => 767,
            ],
            'pathConvert' => [
                'img' => true,
                'background' => true,
                'href' => true,
                'url' => true,
                'absolute' => false,
            ],
            'replaceWord' => new \stdClass(),
            'counter' => [
                'file' => '../runtime/data/counter.dat',
                'useCookie' => true,
                'ipRestriction' => true,
                'commaSeparate' => true,
                'fixedNumber' => 9,
            ],
            'banner' => [
                'counterFile' => '../runtime/data/banner_counter.dat',
            ],
            'accessReport' => [
                'logFile' => '',
                'logCount' => 31,
                'reportFile' => '../runtime/data/access_report.dat',
                'sumDays' => 7,
                'excludeContents' => ['top'],
            ],
        ];

        $table = [
            'version' => '2.1.0',
            'groups' => [
                [
                    'level' => 0,
                    'parent' => '',
                    'groupid' => 'root',
                    'caption' => 'トップ',
                    'url' => '<!-- mgh:CONTENT type="url" target="top" -->',
                    'target' => '_top',
                ],
                [
                    'level' => 1,
                    'parent' => 'root',
                    'groupid' => 'guide',
                    'caption' => '案内',
                    'option' => [
                        'menuDropdown' => false,
                        'menuBarPages' => false,
                        'groupMenuPages' => true,
                    ],
                    'width' => 120,
                    'url' => '<!-- mgh:CONTENT type="url" target="top" -->',
                    'target' => '_top',
                ],
            ],
            'pages' => [
                [
                    'groupid' => 'guide',
                    'pageid' => 'top',
                    'template' => '${template}/page.html',
                    'contents' => [
                        'ja' => [
                            'caption' => 'はじめのページ',
                            'default' => true,
                            'lastupd' => date('Y/m/d'),
                            'content1' => 'contents/welcome.html',
                            'banner1' => 'contents/banner.html',
                        ],
                    ],
                ],
            ],
        ];

        $templateHtml = <<<'HTML'
<!DOCTYPE html>
<html lang="ja">
<head>
  <meta charset="utf-8">
  <title>サンプルサイト</title>
  <link rel="stylesheet" href="./style.css">
</head>
<body>
  <header class="site-header">
    <h1><!-- mgh:CONTENT type="title" key="content1" --></h1>
    <nav class="breadcrumb"><!-- mgh:MENU type="route" --></nav>
  </header>
  <div class="layout">
    <aside class="sidebar">
      <!-- mgh:MENU type="group" level="1" expand="open" -->
      <div class="banner-box"><!-- mgh:BANNER type="rotation" src="contents/banner.html" --></div>
    </aside>
    <main class="content">
      <!-- mgh:CONTENT type="body" key="content1" -->
      <footer class="meta">更新日: <!-- mgh:CONTENT type="value" key="lastupd" --></footer>
    </main>
  </div>
</body>
</html>

HTML;

        $styleCss = <<<'CSS'
body { font-family: "Segoe UI", "Yu Gothic UI", sans-serif; margin: 0; color: #1f2937; background: #f8fafc; }
.site-header { background: #1e3a8a; color: #fff; padding: 16px 24px; }
.site-header h1 { margin: 0 0 6px; font-size: 1.4rem; }
.site-header a { color: #bfdbfe; }
.layout { display: flex; gap: 24px; max-width: 1080px; margin: 24px auto; padding: 0 16px; }
.sidebar { width: 240px; flex-shrink: 0; background: #fff; padding: 16px; border-radius: 8px; border: 1px solid #e2e8f0; }
.content { flex: 1; background: #fff; padding: 24px; border-radius: 8px; border: 1px solid #e2e8f0; }
.banner-box { margin-top: 16px; padding-top: 12px; border-top: 1px solid #e2e8f0; }
.meta { margin-top: 24px; font-size: 0.85rem; color: #64748b; }
.mgh-search-box { margin-top: 8px; }
.mgh-search-box-form { display: flex; gap: 6px; margin: 0; }
.mgh-search-box-input { flex: 1; min-width: 0; padding: 6px 8px; border: 1px solid #cbd5e1; border-radius: 4px; font-size: 0.9rem; }
.mgh-search-box-button { padding: 6px 12px; border: none; border-radius: 4px; background: #2563eb; color: #fff; font-size: 0.9rem; cursor: pointer; }
.mgh-search-box-button:hover { background: #1d4ed8; }

CSS;

        $welcomeHtml = <<<'HTML'
<!DOCTYPE html>
<html lang="ja">
<head>
  <meta charset="utf-8">
  <title>ようこそ</title>
</head>
<body>
  <h2>Merge HTML サイトパッケージ</h2>
  <p>このページは <code>mghstudio init</code> で生成されたサンプルコンテンツです。</p>
  <p>左側のツリーや下部エリア、または VS Code のチャットから設定・本文を編集すると、プレビューが自動で更新されます。</p>
</body>
</html>

HTML;

        $bannerHtml = <<<'HTML'
<!DOCTYPE html>
<html lang="ja">
<head>
  <meta charset="utf-8">
  <title>バナー</title>
</head>
<body>
<!-- mgh-st:BANNER -->
<div style="padding:8px;border:1px solid #cbd5e1;border-radius:6px;text-align:center;">サンプルバナー A</div>
<BR>
<div style="padding:8px;border:1px solid #cbd5e1;border-radius:6px;text-align:center;">サンプルバナー B</div>
<!-- mgh-ed:BANNER -->
</body>
</html>

HTML;

        $files = [
            'conf/mghsite.json' => json_encode($siteConfig, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n",
            'conf/mghtable.json' => json_encode($table, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n",
            'template/default/page.html' => $templateHtml,
            'template/default/style.css' => $styleCss,
            'contents/welcome.html' => $welcomeHtml,
            'contents/banner.html' => $bannerHtml,
        ];

        foreach ($files as $rel => $content) {
            $full = $siteDir . '/' . $rel;
            $dir = dirname($full);
            if (!is_dir($dir) && !mkdir($dir, 0777, true) && !is_dir($dir)) {
                throw new RuntimeException("ディレクトリを作成できません: $dir");
            }
            file_put_contents($full, $content);
        }

        return array_keys($files);
    }

    /**
     * サイトパッケージを ZIP ファイルへまとめる。
     *
     * @return array{zipPath: string, fileCount: int}
     */
    public static function packSite(string $siteDir, string $zipPath, bool $includeRuntime = false): array
    {
        $resolvedSite = realpath($siteDir);
        if ($resolvedSite === false || !is_dir($resolvedSite)) {
            throw new RuntimeException("サイトパッケージディレクトリが存在しません: $siteDir");
        }
        $resolvedSite = rtrim(str_replace('\\', '/', $resolvedSite), '/');
        if (!is_file($resolvedSite . '/conf/mghsite.json') && !is_file($resolvedSite . '/conf/mghconfig.json')) {
            throw new RuntimeException("conf/mghsite.json（または conf/mghconfig.json）が見つかりません: $resolvedSite");
        }

        $targetDirs = self::DEFAULT_DIRS;
        if ($includeRuntime) {
            $targetDirs[] = 'runtime';
        }

        $entries = [];
        foreach ($targetDirs as $dirName) {
            $base = $resolvedSite . '/' . $dirName;
            if (!is_dir($base)) {
                continue;
            }
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::LEAVES_ONLY
            );
            foreach ($iterator as $fileInfo) {
                if (!$fileInfo->isFile() || $fileInfo->isLink()) {
                    continue;
                }
                $full = str_replace('\\', '/', $fileInfo->getPathname());
                $rel = ltrim(substr($full, strlen($resolvedSite)), '/');
                $entries[$rel] = $full;
            }
        }
        ksort($entries);

        $outDir = dirname($zipPath);
        if ($outDir !== '' && $outDir !== '.' && !is_dir($outDir)) {
            mkdir($outDir, 0777, true);
        }
        $tmp = $zipPath . '.tmp.' . bin2hex(random_bytes(4));
        $fp = @fopen($tmp, 'wb');
        if ($fp === false) {
            throw new RuntimeException("ZIP ファイルを作成できません: $zipPath");
        }

        $centralDir = '';
        $offset = 0;
        $count = 0;
        try {
            foreach ($entries as $rel => $fullPath) {
                $data = file_get_contents($fullPath);
                if ($data === false) {
                    throw new RuntimeException("ファイルを読み込めません: $fullPath");
                }
                $uncompressedSize = strlen($data);
                $crc = crc32($data);
                $compressed = gzdeflate($data, 6);
                if ($compressed === false || strlen($compressed) >= $uncompressedSize) {
                    $method = 0;
                    $payload = $data;
                } else {
                    $method = 8;
                    $payload = $compressed;
                }
                $compressedSize = strlen($payload);
                $mtime = filemtime($fullPath) ?: time();
                [$dosTime, $dosDate] = self::unixToDosTime($mtime);
                $nameBytes = $rel;
                $nameLen = strlen($nameBytes);
                $flags = 0x0800; // UTF-8 filename

                $localHeader = pack(
                    'VvvvvvVVVvv',
                    0x04034b50,
                    20,
                    $flags,
                    $method,
                    $dosTime,
                    $dosDate,
                    $crc,
                    $compressedSize,
                    $uncompressedSize,
                    $nameLen,
                    0
                );
                fwrite($fp, $localHeader . $nameBytes . $payload);

                $centralDir .= pack(
                    'VvvvvvvVVVvvvvvVV',
                    0x02014b50,
                    20,
                    20,
                    $flags,
                    $method,
                    $dosTime,
                    $dosDate,
                    $crc,
                    $compressedSize,
                    $uncompressedSize,
                    $nameLen,
                    0,
                    0,
                    0,
                    0,
                    0,
                    $offset
                ) . $nameBytes;

                $offset += strlen($localHeader) + $nameLen + $compressedSize;
                ++$count;
            }

            $centralSize = strlen($centralDir);
            $eocd = pack(
                'VvvvvVVv',
                0x06054b50,
                0,
                0,
                $count,
                $count,
                $centralSize,
                $offset,
                0
            );
            fwrite($fp, $centralDir . $eocd);
        } catch (\Throwable $e) {
            fclose($fp);
            @unlink($tmp);
            throw $e;
        }
        fclose($fp);
        if (!@rename($tmp, $zipPath)) {
            @unlink($zipPath);
            if (!rename($tmp, $zipPath)) {
                @unlink($tmp);
                throw new RuntimeException("ZIP ファイルの配置に失敗しました: $zipPath");
            }
        }

        return ['zipPath' => str_replace('\\', '/', realpath($zipPath) ?: $zipPath), 'fileCount' => $count];
    }

    /**
     * ZIP パッケージを指定フォルダへ展開し、基本構造を検証する。
     *
     * @return array{destDir: string, fileCount: int}
     */
    public static function unpackSite(string $zipPath, string $destDir): array
    {
        if (!is_file($zipPath)) {
            throw new RuntimeException("ZIP ファイルが見つかりません: $zipPath");
        }
        $raw = file_get_contents($zipPath);
        if ($raw === false || strlen($raw) < 22) {
            throw new RuntimeException("ZIP ファイルを読み込めません: $zipPath");
        }

        // EOCD を末尾から探索
        $maxBack = min(strlen($raw), 65557);
        $eocdPos = strrpos(substr($raw, -$maxBack), "\x50\x4b\x05\x06");
        if ($eocdPos === false) {
            throw new RuntimeException('有効な ZIP アーカイブではありません（EOCD 不在）。');
        }
        $eocdPos = strlen($raw) - $maxBack + $eocdPos;
        $eocd = unpack('Vsig/vdisk/vcdDisk/vdiskEntries/vtotalEntries/VcdSize/VcdOffset/vcommentLen', substr($raw, $eocdPos, 22));
        if (!$eocd) {
            throw new RuntimeException('ZIP ヘッダーの解析に失敗しました。');
        }

        if ($eocd['totalEntries'] > self::MAX_UNPACK_ENTRIES) {
            throw new RuntimeException('ZIP エントリ数が上限を超えています。');
        }

        $destDir = rtrim(str_replace('\\', '/', $destDir), '/');
        if (is_link($destDir)) {
            throw new RuntimeException("展開先ディレクトリにシンボリックリンクは指定できません: $destDir");
        }
        if (!is_dir($destDir) && !mkdir($destDir, 0777, true) && !is_dir($destDir)) {
            throw new RuntimeException("展開先ディレクトリを作成できません: $destDir");
        }
        $resolvedDest = rtrim(str_replace('\\', '/', realpath($destDir) ?: $destDir), '/');

        $pos = $eocd['cdOffset'];
        $count = 0;
        $totalExtractedBytes = 0;
        for ($i = 0; $i < $eocd['totalEntries']; ++$i) {
            if ($pos + 46 > strlen($raw)) {
                throw new RuntimeException('ZIP セントラルディレクトリが破損しています。');
            }
            $entry = unpack(
                'Vsig/vverMade/vverNeed/vflags/vmethod/vtime/vdate/Vcrc/VcompSize/VuncompSize/vnameLen/vextraLen/vcommentLen/vdiskStart/vintAttr/VextAttr/VlocalOffset',
                substr($raw, $pos, 46)
            );
            if (!$entry || $entry['sig'] !== 0x02014b50) {
                throw new RuntimeException('ZIP エントリ署名が不正です。');
            }
            $name = substr($raw, $pos + 46, $entry['nameLen']);
            $pos += 46 + $entry['nameLen'] + $entry['extraLen'] + $entry['commentLen'];

            $name = str_replace('\\', '/', $name);
            if (str_ends_with($name, '/')) {
                continue;
            }
            if ($name === '' || str_starts_with($name, '/') || preg_match('~[\x00-\x1f]~', $name) || preg_match('~^[a-zA-Z]:~', $name)) {
                throw new RuntimeException("不正なアーカイブパスを検出しました: $name");
            }
            $parts = explode('/', $name);
            foreach ($parts as $part) {
                if ($part === '' || $part === '.' || $part === '..' || preg_match('~[*?"<>|:]~', $part) || rtrim($part, ' .') !== $part) {
                    throw new RuntimeException("安全でないアーカイブパスを検出しました: $name");
                }
                $stem = strtoupper(explode('.', $part, 2)[0]);
                if (in_array($stem, self::WINDOWS_RESERVED, true)) {
                    throw new RuntimeException("予約されたファイル名を含むアーカイブは展開できません: $name");
                }
            }
            if ($entry['uncompSize'] > self::MAX_UNPACK_FILE_BYTES) {
                throw new RuntimeException("展開ファイルサイズが上限を超えています: $name");
            }

            $localOffset = $entry['localOffset'];
            if ($localOffset + 30 > strlen($raw)) {
                throw new RuntimeException("ローカルファイルヘッダーが破損しています: $name");
            }
            $local = unpack('Vsig/vver/vflags/vmethod/vtime/vdate/Vcrc/Vcomp/Vuncomp/vnameLen/vextraLen', substr($raw, $localOffset, 30));
            if (!$local || $local['sig'] !== 0x04034b50) {
                throw new RuntimeException("ローカルヘッダー署名が不正です: $name");
            }
            $dataStart = $localOffset + 30 + $local['nameLen'] + $local['extraLen'];
            if ($dataStart + $entry['compSize'] > strlen($raw)) {
                throw new RuntimeException("圧縮データの範囲が不正です: $name");
            }
            $compressed = substr($raw, $dataStart, $entry['compSize']);
            if ($entry['method'] === 0) {
                $content = $compressed;
            } elseif ($entry['method'] === 8) {
                $content = @gzinflate($compressed, self::MAX_UNPACK_FILE_BYTES + 1);
                if ($content === false) {
                    throw new RuntimeException("ファイルの展開に失敗しました: $name");
                }
            } else {
                throw new RuntimeException("未対応の圧縮方式 ({$entry['method']}) です: $name");
            }
            $extractedLen = strlen($content);
            if ($extractedLen > self::MAX_UNPACK_FILE_BYTES) {
                throw new RuntimeException("展開ファイルサイズが上限を超えています: $name");
            }
            $totalExtractedBytes += $extractedLen;
            if ($totalExtractedBytes > self::MAX_UNPACK_TOTAL_BYTES) {
                throw new RuntimeException('アーカイブの総展開サイズが上限を超えています。');
            }
            if ((crc32($content) & 0xffffffff) !== ($entry['crc'] & 0xffffffff)) {
                throw new RuntimeException("CRC 検証に失敗しました: $name");
            }

            $checkPath = $resolvedDest;
            foreach ($parts as $part) {
                $checkPath .= '/' . $part;
                if (is_link($checkPath)) {
                    throw new RuntimeException("展開先にシンボリックリンクが含まれています: $name");
                }
            }
            $targetPath = $resolvedDest . '/' . $name;
            $targetDir = dirname($targetPath);
            if (!is_dir($targetDir)) {
                mkdir($targetDir, 0777, true);
            }
            file_put_contents($targetPath, $content);
            ++$count;
        }

        $configFile = $resolvedDest . '/conf/mghsite.json';
        if (!is_file($configFile)) {
            throw new RuntimeException("展開後の検証エラー: conf/mghsite.json が含まれていません ($resolvedDest)");
        }
        $parsed = json_decode((string) file_get_contents($configFile), true, flags: JSON_THROW_ON_ERROR);
        $cfgVer = is_array($parsed) ? ($parsed['configVer'] ?? null) : null;
        if (!is_array($parsed) || !in_array($cfgVer, ['2.0.0', '2.1.0'], true) || !isset($parsed['site']) || !is_array($parsed['site'])) {
            throw new RuntimeException("展開後の検証エラー: conf/mghsite.json の configVer または site スキーマが不正です ($resolvedDest)");
        }

        return ['destDir' => $resolvedDest, 'fileCount' => $count];
    }

    /**
     * @return array{int, int}
     */
    private static function unixToDosTime(int $timestamp): array
    {
        $dt = getdate($timestamp);
        $year = max(1980, min(2107, (int) $dt['year']));
        $dosDate = (($year - 1980) << 9) | ((int) $dt['mon'] << 5) | (int) $dt['mday'];
        $dosTime = ((int) $dt['hours'] << 11) | ((int) $dt['minutes'] << 5) | ((int) $dt['seconds'] >> 1);
        return [$dosTime, $dosDate];
    }
}
