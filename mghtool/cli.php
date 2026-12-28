<?php

declare(strict_types=1);

namespace MergeHtml\Tool;

use InvalidArgumentException;
use JsonException;
use MergeHtml\Core\MergeContext;
use RuntimeException;
use ValueError;
use function MergeHtml\Core\{canonicalPath, defaultFaviconDataUri, ensureDirectory, injectDefaultFavicon, loadConfig, pathsEqual, pathWithin, writeText};
use const MergeHtml\Core\{MGH_CONFIG_VER, MGH_SYSTEM_VER};

require_once dirname(__DIR__) . '/mghcore/bootstrap.php';
require_once __DIR__ . '/i18n.php';
require_once __DIR__ . '/check.php';
require_once __DIR__ . '/pack.php';
require_once __DIR__ . '/release.php';
require_once __DIR__ . '/serve.php';

/**
 * ソースと生成 HTML は UTF-8 で扱い、CLI の標準出力と標準エラーを cmdToolEncode に変換する。
 * 確認入力もここで受け取る。
 */
final class Console
{
    public function __construct(private readonly string $encoding = 'UTF-8')
    {
        if (@iconv('UTF-8', $encoding, '') === false) {
            throw new InvalidArgumentException(t('console.unsupportedEncode', ['encoding' => $encoding]));
        }
    }

    public function write(string $text, bool $error = false): void
    {
        $encoded = @iconv('UTF-8', $this->encoding . '//TRANSLIT', $text);
        fwrite($error ? STDERR : STDOUT, $encoded === false ? $text : $encoded);
    }

    public function confirm(string $message): bool
    {
        $this->write($message . ' [y/n] :');
        $reply = fgets(STDIN);
        return $reply !== false && rtrim($reply, "\r\n") === 'y';
    }
}

/**
 * CLI 引数から共通オプション（--site / --output / -o / --encode / -e / --lang / -l）を抽出し、
 * コマンド名と残りの引数配列を返す。
 *
 * @param list<string> $args
 * @return array{command: ?string, args: list<string>, site: ?string, output: ?string, encode: ?string, lang: ?string}
 */
function parseCliOptions(array $args): array
{
    // まず --lang / -l を先行抽出してエラーメッセージ・ヘルプにも反映させる
    $lang = null;
    $count = count($args);
    for ($i = 0; $i < $count; ++$i) {
        $arg = $args[$i];
        if ($arg === '--lang' || $arg === '-l') {
            if (!isset($args[$i + 1]) || $args[$i + 1] === '') {
                throw new InvalidArgumentException(t('cli.optRequiresLang', ['opt' => $arg]));
            }
            $lang = ToolI18n::setLang($args[++$i]);
        } elseif (str_starts_with($arg, '--lang=')) {
            $val = substr($arg, strlen('--lang='));
            if ($val === '') {
                throw new InvalidArgumentException(t('cli.optRequiresLang', ['opt' => '--lang']));
            }
            $lang = ToolI18n::setLang($val);
        } elseif (str_starts_with($arg, '-l=')) {
            $val = substr($arg, strlen('-l='));
            if ($val === '') {
                throw new InvalidArgumentException(t('cli.optRequiresLang', ['opt' => '-l']));
            }
            $lang = ToolI18n::setLang($val);
        }
    }

    $command = null;
    for ($i = 0; $i < $count; ++$i) {
        $arg = $args[$i];
        if (in_array($arg, ['--help', '-h'], true)) {
            return ['command' => $arg, 'args' => [], 'site' => null, 'output' => null, 'encode' => null, 'lang' => $lang];
        }
        if (in_array($arg, ['--output', '-o', '--encode', '-e', '--site', '--lang', '-l'], true)) {
            ++$i;
            continue;
        }
        if (!str_starts_with($arg, '-')) {
            $command = $arg;
            break;
        }
    }

    $site = null;
    $output = null;
    $encode = null;
    $remaining = [];
    $commandConsumed = false;

    for ($i = 0; $i < $count; ++$i) {
        $arg = $args[$i];
        if (!$commandConsumed && $arg === $command) {
            $commandConsumed = true;
            continue;
        }
        if ($arg === '--lang' || $arg === '-l') {
            ++$i;
            continue;
        }
        if (str_starts_with($arg, '--lang=') || str_starts_with($arg, '-l=')) {
            continue;
        }
        if ($arg === '--output' || $arg === '-o') {
            if (!isset($args[$i + 1]) || $args[$i + 1] === '') {
                throw new InvalidArgumentException(t('cli.optRequiresDir', ['opt' => $arg]));
            }
            $output = $args[++$i];
            if ($command === 'release') {
                $remaining[] = '--output=' . $output;
            }
            continue;
        }
        if (str_starts_with($arg, '--output=')) {
            $val = substr($arg, strlen('--output='));
            if ($val === '') {
                throw new InvalidArgumentException(t('cli.optRequiresDir', ['opt' => '--output']));
            }
            $output = $val;
            if ($command === 'release') {
                $remaining[] = $arg;
            }
            continue;
        }
        if (str_starts_with($arg, '-o=')) {
            $val = substr($arg, strlen('-o='));
            if ($val === '') {
                throw new InvalidArgumentException(t('cli.optRequiresDir', ['opt' => '-o']));
            }
            $output = $val;
            if ($command === 'release') {
                $remaining[] = '--output=' . $output;
            }
            continue;
        }
        if ($arg === '--encode' || $arg === '-e') {
            if (!isset($args[$i + 1]) || $args[$i + 1] === '') {
                throw new InvalidArgumentException(t('cli.optRequiresCharset', ['opt' => $arg]));
            }
            $encode = $args[++$i];
            continue;
        }
        if (str_starts_with($arg, '--encode=')) {
            $val = substr($arg, strlen('--encode='));
            if ($val === '') {
                throw new InvalidArgumentException(t('cli.optRequiresCharset', ['opt' => '--encode']));
            }
            $encode = $val;
            continue;
        }
        if (str_starts_with($arg, '-e=')) {
            $val = substr($arg, strlen('-e='));
            if ($val === '') {
                throw new InvalidArgumentException(t('cli.optRequiresCharset', ['opt' => '-e']));
            }
            $encode = $val;
            continue;
        }
        if ($command !== 'dist-server') {
            if ($arg === '--site') {
                if (!isset($args[$i + 1]) || $args[$i + 1] === '') {
                    throw new InvalidArgumentException(t('cli.optRequiresDir', ['opt' => '--site']));
                }
                $site = $args[++$i];
                if ($command === 'serve') {
                    $remaining[] = '--site=' . $site;
                }
                continue;
            }
            if (str_starts_with($arg, '--site=')) {
                $val = substr($arg, strlen('--site='));
                if ($val === '') {
                    throw new InvalidArgumentException(t('cli.optRequiresDir', ['opt' => '--site']));
                }
                $site = $val;
                if ($command === 'serve') {
                    $remaining[] = $arg;
                }
                continue;
            }
        }
        $remaining[] = $arg;
    }

    return [
        'command' => $command,
        'args' => $remaining,
        'site' => $site,
        'output' => $output,
        'encode' => $encode,
        'lang' => $lang,
    ];
}

/**
 * 設定と端末の文字コードを読み込んでコマンドを実行する。
 *
 * 通常終了や利用者による取り消しでは 0 を返す。
 * 設定や入出力のエラーは標準エラーに理由を出し、1 を返す。
 *
 * @param list<string> $argv 実行ファイル名を含むプロセスの引数。
 */
function cli(array $argv): int
{
    ToolI18n::resetLang();
    $console = new Console();
    try {
        $rawArgs = array_slice($argv, 1);
        $opts = parseCliOptions($rawArgs);
        if ($opts['encode'] !== null) {
            $console = new Console($opts['encode']);
        }
        if ($opts['command'] === null || in_array($opts['command'], ['--help', '-h'], true)) {
            $console->write(t('usage'));
            return 0;
        }
        if ($opts['command'] === 'release') {
            return releasePackage($console, $opts['args']);
        }
        [$config, $tables] = loadConfig(
            siteDir: $opts['site'],
            htmlOutputDir: $opts['output'],
            cmdToolEncode: $opts['encode']
        );
        $console = new Console($config['cmdToolEncode']);
        return runCommand($console, $config, $tables, array_merge([$opts['command']], $opts['args']));
    } catch (InvalidArgumentException | JsonException | RuntimeException | ValueError $error) {
        $console->write($error->getMessage() . "\n", true);
        return 1;
    }
}

/**
 * CLI の引数に従って設定検査、版表示、または静的 HTML 生成を実行する。
 * 短いフラグは連結できる。フラグ以外の最後の引数をページまたはグループの指定に使う。
 */
function runCommand(Console $console, array $config, array $tables, array $args): int
{
    $command = array_shift($args);
    // ヘルプは各コマンドの診断に入る前に共通の使い方を表示する。
    if (
        $command === null || in_array($command, ['--help', '-h'], true)
        || (!$args && in_array($command, ['check', 'merge'], true))
    ) {
        $console->write(t('usage'));
        return 0;
    }
    $flags = $parameter = '';
    $device = 'pc';
    foreach ($args as $arg) {
        if (str_starts_with($arg, '--device=')) {
            $device = \MergeHtml\Core\normalizeDevice(substr($arg, strlen('--device=')));
        } elseif (str_starts_with($arg, '-')) {
            $flags .= substr($arg, 1);
        } else {
            $parameter = $arg;
        }
    }
    switch ($command) {
        case 'version':
            $systemVer = $config['mghSystemVer'] ?? MGH_SYSTEM_VER;
            $console->write("***** Merge HTML version $systemVer *****\n");
            $versions = [
                'config' => $config['mghConfigVer'] ?? MGH_CONFIG_VER,
                'table' => $tables['version'] ?? '',
                'command tools' => $systemVer,
                'main library' => $systemVer,
                'common library' => $systemVer,
                'counter library' => $systemVer,
                'menu library' => $systemVer
            ];
            foreach ($versions as $label => $version) {
                $console->write("  mgh $label : $version\n");
            }
            break;
        case 'check':
            foreach (['g' => checkGroups(...), 'c' => checkContents(...), 'r' => checkRoute(...)] as $flag => $check) {
                if (str_contains($flags, $flag)) {
                    $check($console, $config, $tables);
                }
            }
            break;
        case 'merge':
            mergePages($console, $config, $tables, $flags, $parameter, $device);
            break;
        case 'release':
            return releasePackage($console, $args);
        case 'serve':
            return serveServer($console, $config, $args);
        default:
            $console->write(t('cli.unknownCommand', ['command' => $command]) . "\n");
    }
    return 0;
}

/**
 * 全件、グループ、単一コンテンツの順に指定を判定し、静的 HTML を生成する。
 * コンテンツ ID を出力ファイル名に使い、-p 指定時は関連素材も収集する。
 */
function mergePages(Console $console, array $config, array $tables, string $flags, string $parameter, string $device = 'pc'): void
{
    $output = $config['htmlOutputDir'];
    // クリーン処理から素材を守るため、docRoot、その祖先、ファイルシステムのルートを出力先から除外する。
    if (pathWithin($config['docRoot'], $output) || preg_match('~^(?:[a-z]:|//[^/]+/[^/]+)?/$~i', $output)) {
        throw new InvalidArgumentException(t('cli.outputDedicatedDir'));
    }
    $pack = str_contains($flags, 'p');
    $all = str_contains($flags, 'a');
    $byGroup = str_contains($flags, 'g');
    // ページ ID のない定義を飛ばし、出力先を変更する前に対象ページ／コンテンツのファイル名を検証する。
    $validateSegment = static function (string $segment): void {
        if (
            $segment === '' || preg_match('~[/\\\\\x00-\x1f]~', $segment) || $segment === '.' || $segment === '..'
            || (PHP_OS_FAMILY === 'Windows' && preg_match('~[:*?"<>|]|^(?:CON|PRN|AUX|NUL|COM[1-9]|LPT[1-9])(?:\.|$)~i', $segment))
        ) {
            throw new InvalidArgumentException(t('cli.invalidContentId', ['id' => $segment]));
        }
    };
    [$paramPageId, $paramContentId] = \MergeHtml\Core\parseTargetId($parameter);
    $selected = [];
    foreach ($tables['pages'] ?? [] as $row) {
        $pageId = (string) ($row['pageid'] ?? '');
        $contentsMap = $row['contents'] ?? null;
        if ($pageId === '' || !is_array($contentsMap) || $contentsMap === []) {
            continue;
        }
        if (!$all) {
            if ($byGroup) {
                if (($row['groupid'] ?? '') !== $parameter) {
                    continue;
                }
            } elseif ($pageId !== $paramPageId) {
                continue;
            }
        }
        $validateSegment($pageId);
        if (!$all && !$byGroup && $paramContentId !== null) {
            if (!isset($contentsMap[$paramContentId]) || !is_array($contentsMap[$paramContentId])) {
                continue;
            }
            $validateSegment($paramContentId);
            $selected[] = ['target' => "$pageId/$paramContentId", 'filename' => "$output/$pageId/$paramContentId.html"];
            continue;
        }
        // デフォルト（<pageid>.html）と各コンテンツパターン（<pageid>/<contentid>.html）を出力する。
        $selected[] = ['target' => $pageId, 'filename' => "$output/$pageId.html"];
        foreach (array_keys($contentsMap) as $cid) {
            $cidStr = (string) $cid;
            $validateSegment($cidStr);
            $selected[] = ['target' => "$pageId/$cidStr", 'filename' => "$output/$pageId/$cidStr.html"];
        }
    }
    $imageDirectory = $output . '/image';
    // 画像の出力とクリーンは、出力先の実ディレクトリ image/ に限定する。
    if ($pack && (is_link($imageDirectory) || !pathsEqual(canonicalPath($imageDirectory), $imageDirectory))) {
        throw new InvalidArgumentException(t('cli.imageDirInsideOutput'));
    }
    $confirm = static function (string $message) use ($console, $output, $flags): bool {
        if (str_contains($flags, 'f') || $console->confirm("$message '$output'")) {
            return true;
        }
        $console->write(t('cli.processCanceled') . "\n");
        return false;
    };
    if (!is_dir($output)) {
        if (!$confirm(t('cli.confirmCreateOutput'))) {
            return;
        }
        ensureDirectory($output);
    }
    if ($pack && !is_dir($imageDirectory)) {
        if (!$confirm(t('cli.confirmCreateImageDir'))) {
            return;
        }
        ensureDirectory($imageDirectory);
    }
    if (str_contains($flags, 'c')) {
        if (!$confirm(t('cli.confirmClearOutput'))) {
            return;
        }
        clearOutputFiles($output);
        if ($pack) {
            clearOutputFiles($imageDirectory);
        }
    }
    if (!$selected && !$all && !$byGroup) {
        $console->write(t('cli.contentNotFound', ['id' => $parameter]) . "\n");
        return;
    }
    $console->write(t('cli.mergeStart') . "\n");
    // 全ページで素材の変換履歴を共有する。
    $packer = $pack
        ? new Packer($output, $console, (string) ($config['docRoot'] ?? ''), (bool) ($config['upperLevelAccess'] ?? false))
        : null;
    $neededCoreAssets = [];
    foreach ($selected as $entry) {
        $target = $entry['target'];
        $filename = $entry['filename'];
        $console->write(t('cli.makingHtml', ['filename' => $filename]) . "\n");
        $context = new MergeContext($config, $tables, $target, local: true, device: $device);
        $text = $context->mergeHtml();
        foreach (['mghmenu.js', 'mghform.js', 'mghmenu.css', 'mghsearch.css', 'mghsearch.js', 'mghselector.css', 'mghselector.js'] as $coreAsset) {
            if (str_contains($text, '/' . $coreAsset)) {
                $neededCoreAssets[$coreAsset] = true;
            }
        }
        $faviconUri = defaultFaviconDataUri();
        if ($faviconUri !== '') {
            $text = injectDefaultFavicon($text, $faviconUri, $config['docRoot']);
        }
        writeText($filename, $packer ? $packer->packFile($text, $filename) : $text);
    }
    foreach (array_keys($neededCoreAssets) as $coreAsset) {
        $assetSrc = dirname(__DIR__) . '/mghcore/assets/' . $coreAsset;
        if (is_file($assetSrc)) {
            $assetRaw = @file_get_contents($assetSrc);
            if ($assetRaw !== false) {
                writeText(rtrim($output, '/') . '/' . $coreAsset, $assetRaw);
            }
        }
    }
    $console->write(t('cli.processComplete') . "\n");
}

/**
 * 指定した出力ディレクトリの直下にあるファイルを削除する。
 */
function clearOutputFiles(string $directory): void
{
    foreach (new \FilesystemIterator($directory) as $file) {
        if ($file->isFile() && !@unlink($file->getPathname())) {
            throw new RuntimeException(t('cli.deleteOutputFailed', ['path' => $file->getPathname()]));
        }
    }
}
