<?php

declare(strict_types=1);

namespace Santa;

/** Russian, English, Latvian, Lithuanian: one array file each in lang/. Keys missing in a language fall back to English. */
final class I18n
{
    public const LANGS = ['ru', 'en', 'lv', 'lt'];

    /** @var array<string, array<string, string>> */
    private static array $cache = [];

    public static function detect(?string $cookie, string $acceptLanguage): string
    {
        if ($cookie !== null && in_array($cookie, self::LANGS, true)) {
            return $cookie;
        }

        // the browser's first preferred language we have; otherwise English
        foreach (explode(',', $acceptLanguage) as $part) {
            $code = strtolower(substr(trim($part), 0, 2));
            if (in_array($code, self::LANGS, true)) {
                return $code;
            }
        }

        return 'en';
    }

    /** @param array<string, string|int> $params */
    public static function t(string $lang, string $key, array $params = []): string
    {
        $text = self::table($lang)[$key] ?? self::table('en')[$key] ?? $key;
        foreach ($params as $k => $v) {
            $text = str_replace('{' . $k . '}', (string) $v, $text);
        }

        return $text;
    }

    /** @return array<string, string> */
    private static function table(string $lang): array
    {
        if (!in_array($lang, self::LANGS, true)) {
            $lang = 'en';
        }

        return self::$cache[$lang] ??= require dirname(__DIR__) . "/lang/$lang.php";
    }
}
