<?php

declare(strict_types=1);

namespace MergeHtml\Studio;

/**
 * 起動中の mghstudio ローカルサーバー情報（ポート・PID・制御トークン）を
 * OS の一時ディレクトリ配下でサイトパッケージ単位に管理する。
 */
final class RuntimeState
{
    public static function stateFilePath(string $siteDir): string
    {
        $normalized = self::normalizeSiteDir($siteDir);
        $hash = hash('sha256', strtolower($normalized));
        $baseTmp = rtrim(str_replace('\\', '/', sys_get_temp_dir()), '/');
        $suffix = PHP_OS_FAMILY !== 'Windows' && function_exists('posix_geteuid')
            ? '-' . posix_geteuid()
            : '';
        $dir = $baseTmp . '/mghstudio-runtime' . $suffix;
        if (is_link($dir)) {
            throw new \RuntimeException("ランタイム状態ディレクトリがシンボリックリンクです: $dir");
        }
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        if (PHP_OS_FAMILY !== 'Windows' && is_dir($dir)) {
            @chmod($dir, 0700);
        }
        return $dir . '/' . substr($hash, 0, 16) . '.json';
    }

    public static function save(string $siteDir, int $port, string $token, int $pid): string
    {
        $file = self::stateFilePath($siteDir);
        $payload = [
            'siteDir' => self::normalizeSiteDir($siteDir),
            'port' => $port,
            'token' => $token,
            'pid' => $pid,
            'startedAt' => date(DATE_ATOM),
        ];
        $tmp = $file . '.tmp.' . bin2hex(random_bytes(4));
        file_put_contents($tmp, json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
        if (PHP_OS_FAMILY !== 'Windows') {
            @chmod($tmp, 0600);
        }
        if (!@rename($tmp, $file)) {
            @unlink($file);
            @rename($tmp, $file);
        }
        return $file;
    }

    public static function load(string $siteDir): ?array
    {
        $file = self::stateFilePath($siteDir);
        if (!is_file($file)) {
            return null;
        }
        $raw = @file_get_contents($file);
        if ($raw === false) {
            return null;
        }
        try {
            $data = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
            if (!is_array($data) || !isset($data['port'], $data['token'])) {
                return null;
            }
            return $data;
        } catch (\Throwable) {
            return null;
        }
    }

    public static function clear(string $siteDir): void
    {
        $file = self::stateFilePath($siteDir);
        if (is_file($file)) {
            @unlink($file);
        }
    }

    public static function isReachable(array $state): bool
    {
        $port = (int) ($state['port'] ?? 0);
        if ($port <= 0 || $port > 65535) {
            return false;
        }
        $socket = @stream_socket_client("tcp://127.0.0.1:$port", $errno, $errstr, 0.3);
        if ($socket === false) {
            return false;
        }
        fclose($socket);
        return true;
    }

    public static function normalizeSiteDir(string $siteDir): string
    {
        $resolved = realpath($siteDir);
        return rtrim(str_replace('\\', '/', $resolved !== false ? $resolved : $siteDir), '/');
    }
}
