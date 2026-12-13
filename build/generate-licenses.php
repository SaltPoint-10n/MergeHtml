<?php

declare(strict_types=1);

/**
 * 配布パッケージ用の licenses/ フォルダを一括生成する。
 *
 * 使い方:
 *   php build/generate-licenses.php --project=<root> --out=<licenses-dir> --platform=<win|mac>
 *       [--php-license=<path>] [--php-version=<ver>]
 */

function parseArgs(array $argv): array
{
    $opts = [
        'project' => dirname(__DIR__),
        'out' => '',
        'platform' => 'win',
        'php-license' => '',
        'php-version' => '8.3',
    ];
    foreach (array_slice($argv, 1) as $arg) {
        if (str_starts_with($arg, '--') && str_contains($arg, '=')) {
            [$k, $v] = explode('=', substr($arg, 2), 2);
            if (array_key_exists($k, $opts)) {
                $opts[$k] = trim($v);
            }
        }
    }
    if ($opts['out'] === '') {
        fwrite(STDERR, "Error: --out=<licenses-dir> is required.\n");
        exit(1);
    }
    if (!in_array($opts['platform'], ['win', 'mac'], true)) {
        fwrite(STDERR, "Error: --platform must be 'win' or 'mac'.\n");
        exit(1);
    }
    return $opts;
}

function ensureDir(string $dir): void
{
    if (!is_dir($dir) && !mkdir($dir, 0777, true) && !is_dir($dir)) {
        throw new RuntimeException("Could not create directory: $dir");
    }
}

function findPackageLicenseFile(string $pkgDir): ?string
{
    $candidates = ['LICENSE', 'LICENSE.txt', 'LICENSE.md', 'COPYING', 'COPYING.txt'];
    foreach ($candidates as $name) {
        $full = $pkgDir . '/' . $name;
        if (is_file($full)) {
            return $full;
        }
    }
    $entries = @scandir($pkgDir) ?: [];
    foreach ($entries as $entry) {
        if (preg_match('/^licen[cs]e/i', $entry) && is_file("$pkgDir/$entry")) {
            return "$pkgDir/$entry";
        }
    }
    return null;
}

$opts = parseArgs($argv);
$projectRoot = rtrim(str_replace('\\', '/', realpath($opts['project']) ?: $opts['project']), '/');
$outDir = rtrim(str_replace('\\', '/', $opts['out']), '/');
$platform = $opts['platform'];
$phpVersion = $opts['php-version'] !== '' ? $opts['php-version'] : '8.3';

ensureDir($outDir);
ensureDir("$outDir/composer");

// 1. Merge HTML 本体ライセンス（LICENSE -> licenses/LICENSE.txt）
$rootLicense = "$projectRoot/LICENSE";
if (!is_file($rootLicense)) {
    fwrite(STDERR, "Error: Project LICENSE file not found: $rootLicense\n");
    exit(1);
}
copy($rootLicense, "$outDir/LICENSE.txt");

// 2. PHP 8.3 ランタイムライセンス（licenses/PHP-LICENSE.txt）
$phpLicenseSrc = $opts['php-license'];
if ($phpLicenseSrc !== '' && is_file($phpLicenseSrc)) {
    copy($phpLicenseSrc, "$outDir/PHP-LICENSE.txt");
} else {
    $fallbackPhpLicense = <<<TEXT
The PHP License, version 3.01
Copyright (c) 1999 - 2026 The PHP Group. All rights reserved.

This product includes PHP software, freely available from
<http://www.php.net/software/>.

For the full text of the PHP License 3.01, see:
https://www.php.net/license/3_01.txt
TEXT;
    file_put_contents("$outDir/PHP-LICENSE.txt", $fallbackPhpLicense . "\n");
}

// 3. Composer 本番依存パッケージのライセンス原本を収集
$lockPath = "$projectRoot/composer.lock";
$composerEntries = [];
if (is_file($lockPath)) {
    $lock = json_decode((string) file_get_contents($lockPath), true, flags: JSON_THROW_ON_ERROR);
    foreach (($lock['packages'] ?? []) as $pkg) {
        if (!is_array($pkg) || empty($pkg['name'])) {
            continue;
        }
        $name = (string) $pkg['name'];
        $version = (string) ($pkg['version'] ?? '');
        $licenses = isset($pkg['license']) && is_array($pkg['license'])
            ? implode(', ', $pkg['license'])
            : 'Unknown';
        $safeFile = str_replace('/', '-', $name) . '-LICENSE.txt';
        $pkgDir = "$projectRoot/vendor/$name";
        $licSrc = is_dir($pkgDir) ? findPackageLicenseFile($pkgDir) : null;
        if ($licSrc !== null) {
            copy($licSrc, "$outDir/composer/$safeFile");
        } else {
            file_put_contents(
                "$outDir/composer/$safeFile",
                "$name ($version)\nLicense: $licenses\n"
            );
        }
        $composerEntries[] = [
            'name' => $name,
            'version' => $version,
            'license' => $licenses,
            'file' => "composer/$safeFile",
        ];
    }
}

// 4. 同梱フロントエンドライブラリ（Ace Editor）ライセンス
$aceLicenseSrc = "$projectRoot/mghstudio/public/vendor/ace/LICENSE";
$hasAceLicense = is_file($aceLicenseSrc);
if ($hasAceLicense) {
    copy($aceLicenseSrc, "$outDir/ace-LICENSE.txt");
}

// 5. macOS 静的ビルド（static-php-cli）関連ライセンス
if ($platform === 'mac') {
    $spcText = <<<TEXT
static-php-cli (SPC) - Prebuilt Static PHP Binary for macOS
Project: https://github.com/crazywhalecc/static-php-cli
License: MIT License

The bundled macOS static PHP binary is built using static-php-cli and statically
links standard open-source C libraries required by PHP (such as zlib, libxml2,
libiconv, oniguruma, etc., distributed under MIT / BSD / zlib permissive licenses).

For full source and upstream license details of static-php-cli and bundled libraries, see:
https://github.com/crazywhalecc/static-php-cli
https://static-php.dev/
TEXT;
    file_put_contents("$outDir/static-php-cli-LICENSE.txt", $spcText . "\n");
}

// 6. THIRD_PARTY_LICENSES.txt（必須告知文＋一覧サマリー）
$lines = [];
$lines[] = 'Third-Party Software Notices and Licenses';
$lines[] = '=========================================';
$lines[] = '';
$lines[] = 'This product includes PHP software, freely available from <http://www.php.net/software/>.';
$lines[] = '';
$lines[] = 'Merge HTML itself is licensed under the BSD 3-Clause License (see licenses/LICENSE.txt).';
$lines[] = 'The portable package bundles the following open-source third-party components:';
$lines[] = '';
$lines[] = '1. PHP Runtime';
$lines[] = "   - Component : PHP $phpVersion (" . ($platform === 'mac' ? 'macOS static-php-cli binary' : 'Windows official NTS x64 binary') . ')';
$lines[] = '   - License   : PHP License 3.01';
$lines[] = '   - File      : licenses/PHP-LICENSE.txt';
if ($platform === 'mac') {
    $lines[] = '   - Builder   : static-php-cli (MIT License) — see licenses/static-php-cli-LICENSE.txt';
}
$lines[] = '';
$lines[] = '2. PHP Libraries (Composer production dependencies)';
if ($composerEntries === []) {
    $lines[] = '   (none)';
} else {
    foreach ($composerEntries as $entry) {
        $lines[] = sprintf(
            '   - %s (%s) : %s — see licenses/%s',
            $entry['name'],
            $entry['version'],
            $entry['license'],
            $entry['file']
        );
    }
}
if ($hasAceLicense) {
    $lines[] = '';
    $lines[] = '3. Bundled Frontend Libraries (mghstudio)';
    $lines[] = '   - Ace Editor (Ajax.org B.V.) : BSD 3-Clause License — see licenses/ace-LICENSE.txt';
}
$lines[] = '';

file_put_contents("$outDir/THIRD_PARTY_LICENSES.txt", implode("\n", $lines));

echo "Generated licenses in $outDir (" . count($composerEntries) . " Composer packages, platform=$platform)\n";
