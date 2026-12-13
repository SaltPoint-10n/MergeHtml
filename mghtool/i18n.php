<?php

declare(strict_types=1);

namespace MergeHtml\Tool;

use InvalidArgumentException;

const DEFAULT_TOOL_LANG = 'en';

/** @var list<string> */
const SUPPORTED_TOOL_LANGS = ['en', 'ja', 'zh-CN', 'es', 'fr', 'de', 'pt'];

final class ToolI18n
{
    private static string $currentLang = DEFAULT_TOOL_LANG;

    /** @var array<string, array<string, string>> */
    private static array $cache = [];

    public static function getLang(): string
    {
        return self::$currentLang;
    }

    public static function setLang(string $lang): string
    {
        self::$currentLang = self::normalizeLang($lang);
        return self::$currentLang;
    }

    public static function resetLang(): void
    {
        self::$currentLang = DEFAULT_TOOL_LANG;
    }

    public static function normalizeLang(string $raw): string
    {
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return DEFAULT_TOOL_LANG;
        }
        $lower = strtolower(str_replace('_', '-', $trimmed));
        $map = [
            'en' => 'en',
            'ja' => 'ja',
            'jp' => 'ja',
            'zh' => 'zh-CN',
            'zh-cn' => 'zh-CN',
            'zh-hans' => 'zh-CN',
            'es' => 'es',
            'fr' => 'fr',
            'de' => 'de',
            'pt' => 'pt',
        ];
        if (isset($map[$lower])) {
            return $map[$lower];
        }
        $prefix = explode('-', $lower, 2)[0];
        if (isset($map[$prefix])) {
            return $map[$prefix];
        }
        throw new InvalidArgumentException(
            "Unsupported language: '$raw'. Supported languages: " . implode(', ', SUPPORTED_TOOL_LANGS)
        );
    }

    /**
     * @return array<string, string>
     */
    public static function loadDict(string $lang): array
    {
        $code = self::normalizeLang($lang);
        if (!isset(self::$cache[$code])) {
            $file = __DIR__ . '/lang/' . $code . '.php';
            if (is_file($file)) {
                $loaded = require $file;
                self::$cache[$code] = is_array($loaded) ? $loaded : [];
            } else {
                self::$cache[$code] = [];
            }
        }
        return self::$cache[$code];
    }

    /**
     * @param array<string, scalar> $params
     */
    public static function t(string $key, array $params = [], ?string $lang = null): string
    {
        $code = $lang !== null ? self::normalizeLang($lang) : self::$currentLang;
        $dict = self::loadDict($code);
        $text = $dict[$key] ?? self::loadDict(DEFAULT_TOOL_LANG)[$key] ?? $key;
        if ($params !== []) {
            $replace = [];
            foreach ($params as $k => $v) {
                $replace['{' . $k . '}'] = (string) $v;
            }
            $text = strtr($text, $replace);
        }
        return $text;
    }
}

/**
 * @param array<string, scalar> $params
 */
function t(string $key, array $params = [], ?string $lang = null): string
{
    return ToolI18n::t($key, $params, $lang);
}
