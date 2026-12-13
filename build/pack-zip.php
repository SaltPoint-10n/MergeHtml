<?php

declare(strict_types=1);

/**
 * OS 非依存の標準 ZIP ビルダー（PHP 標準 zlib のみで動作）。
 *
 * - .agents/ .claude/ .github/ などのドットディレクトリを保持しつつ、
 *   .git / .DS_Store / Thumbs.db / __pycache__ のみを明示除外する。
 * - Unix パーミッションビット（0755 / 0644）を Central Directory に正しく設定するため、
 *   Windows 上からでも macOS 向け実行権限付き ZIP を確実に生成できる。
 *
 * 使い方:
 *   php build/pack-zip.php --source=<dir> --output=<out.zip> [--prefix=MergeHtml] [--exec=a,b,c]
 */

const EXCLUDED_NAMES = [
    '.git',
    '.DS_Store',
    'Thumbs.db',
    '__pycache__',
];

function parseZipArgs(array $argv): array
{
    $opts = [
        'source' => '',
        'output' => '',
        'prefix' => '',
        'exec' => '',
    ];
    foreach (array_slice($argv, 1) as $arg) {
        if (str_starts_with($arg, '--') && str_contains($arg, '=')) {
            [$k, $v] = explode('=', substr($arg, 2), 2);
            if (array_key_exists($k, $opts)) {
                $opts[$k] = trim($v);
            }
        }
    }
    if ($opts['source'] === '' || $opts['output'] === '') {
        fwrite(STDERR, "Usage: php build/pack-zip.php --source=<dir> --output=<out.zip> [--prefix=MergeHtml] [--exec=rel1,rel2]\n");
        exit(1);
    }
    return $opts;
}

function unixToDosTime(int $timestamp): array
{
    $dt = getdate($timestamp);
    $year = max(1980, min(2107, (int) $dt['year']));
    $dosDate = (($year - 1980) << 9) | ((int) $dt['mon'] << 5) | (int) $dt['mday'];
    $dosTime = ((int) $dt['hours'] << 11) | ((int) $dt['minutes'] << 5) | ((int) $dt['seconds'] >> 1);
    return [$dosTime, $dosDate];
}

function shouldMarkExecutable(string $relPath, array $execRules): bool
{
    if (in_array($relPath, $execRules, true)) {
        return true;
    }
    foreach ($execRules as $rule) {
        if (str_ends_with($rule, '/') && str_starts_with($relPath, $rule)) {
            return true;
        }
    }
    if (str_ends_with($relPath, '.command') || str_ends_with($relPath, '.sh')) {
        return true;
    }
    return false;
}

$opts = parseZipArgs($argv);
$sourceReal = realpath($opts['source']);
if ($sourceReal === false || !is_dir($sourceReal)) {
    fwrite(STDERR, "Error: Source directory not found: {$opts['source']}\n");
    exit(1);
}
$sourceDir = rtrim(str_replace('\\', '/', $sourceReal), '/');
$outputPath = str_replace('\\', '/', $opts['output']);
$prefix = trim(str_replace('\\', '/', $opts['prefix']), '/');
$execRules = array_values(array_filter(array_map(
    static fn (string $s): string => ltrim(str_replace('\\', '/', trim($s)), '/'),
    $opts['exec'] !== '' ? explode(',', $opts['exec']) : []
), static fn (string $s): bool => $s !== ''));

$entries = [];
$iterator = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($sourceDir, FilesystemIterator::SKIP_DOTS),
    RecursiveIteratorIterator::LEAVES_ONLY
);

foreach ($iterator as $fileInfo) {
    if (!$fileInfo->isFile() || $fileInfo->isLink()) {
        continue;
    }
    $full = str_replace('\\', '/', $fileInfo->getPathname());
    $rel = ltrim(substr($full, strlen($sourceDir)), '/');
    $segments = explode('/', $rel);
    $skip = false;
    foreach ($segments as $seg) {
        if (in_array($seg, EXCLUDED_NAMES, true) || str_ends_with($seg, '.pyc')) {
            $skip = true;
            break;
        }
    }
    if ($skip) {
        continue;
    }
    $entries[$rel] = $full;
}
ksort($entries, SORT_STRING);

$outDir = dirname($outputPath);
if ($outDir !== '' && $outDir !== '.' && !is_dir($outDir)) {
    mkdir($outDir, 0777, true);
}

$tmpPath = $outputPath . '.tmp.' . bin2hex(random_bytes(4));
$fp = @fopen($tmpPath, 'wb');
if ($fp === false) {
    fwrite(STDERR, "Error: Could not create temporary ZIP: $tmpPath\n");
    exit(1);
}

$centralDir = '';
$offset = 0;
$count = 0;
$execCount = 0;

try {
    foreach ($entries as $rel => $fullPath) {
        $data = file_get_contents($fullPath);
        if ($data === false) {
            throw new RuntimeException("Could not read file: $fullPath");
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
        [$dosTime, $dosDate] = unixToDosTime($mtime);

        $zipName = $prefix !== '' ? "$prefix/$rel" : $rel;
        $nameLen = strlen($zipName);
        $flags = 0x0800; // UTF-8 filename flag

        $isExec = shouldMarkExecutable($rel, $execRules);
        if ($isExec) {
            ++$execCount;
        }
        $unixMode = $isExec ? 0100755 : 0100644;
        $extAttr = $unixMode << 16;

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
        fwrite($fp, $localHeader . $zipName . $payload);

        $centralDir .= pack(
            'VvvvvvvVVVvvvvvVV',
            0x02014b50,
            0x0314, // version made by: Unix (3) + ZIP 2.0 (20)
            20,     // version needed to extract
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
            $extAttr,
            $offset
        ) . $zipName;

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
} catch (Throwable $e) {
    fclose($fp);
    @unlink($tmpPath);
    fwrite(STDERR, 'Error: ' . $e->getMessage() . "\n");
    exit(1);
}

fclose($fp);
if (!@rename($tmpPath, $outputPath)) {
    @unlink($outputPath);
    if (!rename($tmpPath, $outputPath)) {
        @unlink($tmpPath);
        fwrite(STDERR, "Error: Could not place output ZIP: $outputPath\n");
        exit(1);
    }
}

echo "Created ZIP: $outputPath ($count files, $execCount executable)\n";
