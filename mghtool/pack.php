<?php

declare(strict_types=1);

namespace MergeHtml\Tool;

use function MergeHtml\Core\{absolutePath, canonicalPath, pathWithin, pathsEqual, readLines, relativePath, replaceFile, writeText};

/**
 * CLI の merge -p で静的出力用の素材を集め、参照パスを出力先に合わせて変換する。
 *
 * 同じ CLI 実行内で変換済みの素材と割り当てたファイル名を記録し、
 * 複数ページが共有する素材の変換先を再利用する。
 */
final class Packer
{
    private array $files = [];
    private array $used = [];

    /**
     * 出力先を受け取り、この実行で共有する素材の変換履歴を空の状態から始める。
     */
    public function __construct(
        private readonly string $output,
        private readonly Console $console,
        private readonly ?string $docRoot = null,
        private readonly bool $upperLevelAccess = false,
    ) {
    }

    /**
     * 参照元パスが許可されたディレクトリ（docRoot または出力先）内かつシンボリックリンクでないか確認する。
     */
    private function isAllowedSource(string $source): bool
    {
        if (is_link($source)) {
            return false;
        }
        if ($this->upperLevelAccess || $this->docRoot === null || $this->docRoot === '') {
            return true;
        }
        $resolved = canonicalPath($source);
        return pathWithin($resolved, canonicalPath($this->docRoot))
            || pathWithin($resolved, canonicalPath($this->output));
    }

    /**
     * 元ファイルを基準に素材を解決し、コピー先への参照に変換する。
     * クエリとフラグメントは変換後の参照にも引き継ぐ。
     */
    private function packReference(string $value, string $base): string
    {
        $value = trim($value, " \t\n\r\"'");
        if ($value === '' || str_starts_with($value, '#') || str_starts_with($value, '//')
            || preg_match('~^(?![a-z]:[/\\\\])[a-z][a-z0-9+.-]*:~i', $value)) {
            return $value;
        }
        preg_match('~^([^?#]*)(.*)$~s', $value, $parts);
        [, $path, $suffix] = $parts;
        if ($path === '') {
            return $value;
        }
        $decoded = rawurldecode($path);
        if ($decoded !== $path && !preg_match('~[\x00-\x1f]~', $decoded)
            && substr_count($decoded, '/') === substr_count($path, '/')
            && substr_count($decoded, '\\') === substr_count($path, '\\')) {
            $path = $decoded;
        }
        if (str_starts_with($path, '/') && !is_file($path)) {
            return $value;
        }
        if (preg_match('~^(?:\.\.?/)*(?:mghmenu\.js|mghform\.js|mghmenu\.css|mghsearch\.css|mghsearch\.js|mghselector\.css|mghselector\.js)$~', $path)) {
            return $value;
        }
        $source = absolutePath($base, $path, true);
        if (!$this->isAllowedSource($source)) {
            return $value;
        }
        return $this->packFileReference($source, $base) . $suffix;
    }

    /**
     * 素材を必要に応じてコピーし、静的出力から参照する名前を返す。
     *
     * HTML への参照は相対リンクに変換する。画像は image/、その他のコピー対象は
     * 出力直下に置き、ファイル名が衝突する場合は連番を付ける。
     */
    private function packFileReference(string $source, string $base = ''): string
    {
        $baseDir = $base !== '' && pathWithin(dirname($base), $this->output) ? dirname($base) : $this->output;
        $relPrefix = relativePath($this->output, $baseDir);
        $relPrefix = $relPrefix === '.' ? './' : rtrim($relPrefix, '/') . '/';

        if (isset($this->files[$source])) {
            $stored = $this->files[$source];
            return $relPrefix . ltrim(substr($stored, 2), '/');
        }
        $name = basename($source);
        $extension = pathinfo($name, PATHINFO_EXTENSION);
        $type = strtolower($extension);
        if ($type === 'html' || $type === 'htm') {
            return relativePath($source, $baseDir);
        }
        if ($name === '.' || $name === '..' || $name === '') {
            return relativePath($source, $baseDir);
        }
        $directory = in_array($type, ['bmp', 'jpg', 'jpeg', 'gif', 'png'], true) ? 'image/' : '';
        $relative = $directory . $name;
        $number = 0;
        $stem = pathinfo($name, PATHINFO_FILENAME);
        $targetKey = static fn(string $name): string => PHP_OS_FAMILY === 'Windows' ? strtolower($name) : $name;
        while (isset($this->used[$targetKey($relative)])) {
            ++$number;
            $relative = "$directory$stem($number)" . ($extension === '' ? '' : ".$extension");
        }
        $target = $this->output . '/' . $relative;
        // 参照先を先に記録し、CSS の相互参照や循環インポートでも同じ変換先を使う。
        $this->used[$targetKey($relative)] = true;
        // ファイル名を URL エンコードし、空白や連番の括弧を含む名前も HTML と CSS から参照できるようにする。
        $this->files[$source] = './' . $directory . rawurlencode(basename($relative));
        if (!is_file($source)) {
            $this->console->write(t('pack.fileNotFound', ['source' => $source]) . "\n");
        } elseif (!pathsEqual(canonicalPath($source), $target)) {
            $this->console->write(t('pack.copy', ['source' => $source, 'target' => $target]) . "\n");
            if ($type === 'css') {
                writeText($target, $this->packFile(implode(readLines($source)), $source));
            } else {
                replaceFile($target, static fn(string $temporary): bool => @copy($source, $temporary));
            }
        }
        return $relPrefix . ltrim(substr($this->files[$source], 2), '/');
    }

    /**
     * HTML と CSS 中の素材参照を書き換えた文字列を返す。
     * $base は参照元ファイルのパス。HTML の二重引用符付き属性、CSS の url()、
     * 二重引用符付きの @import を処理する。
     */
    public function packFile(string $text, string $base): string
    {
        $text = preg_replace_callback('~<[^>]+>~', fn(array $tag): string =>
            preg_replace_callback('~(?<![\w:-])((?:src|background|href)\s*=\s*")([^"]+)(")~i',
                fn(array $match): string => $match[1] . $this->packReference($match[2], $base) . $match[3], $tag[0]), $text);
        $text = preg_replace_callback('~url\s*\(([^)]+)\)~i', fn(array $match): string =>
            'url(' . $this->packReference($match[1], $base) . ')', $text);
        return preg_replace_callback('~(@import\s*")([^"]+)(")~i', fn(array $match): string =>
            $match[1] . $this->packReference($match[2], $base) . $match[3], $text);
    }
}
