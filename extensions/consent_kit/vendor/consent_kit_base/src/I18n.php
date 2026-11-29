<?php
// SPDX-License-Identifier: MIT
declare(strict_types=1);

namespace Klxm\ConsentKitBase;

/**
 * Fixed texts of the consent kit – German source texts as keys, translations in lang/site/{code}.php (banner,
 * placeholders: language of the page) and lang/admin/{code}.php (admin, CLI: language of the user).
 * Placeholders {name} are replaced from $params. Missing translation → the German source text.
 */
final class I18n
{
    /** @var array<string, array<string, string>> */
    private static array $files = [];

    /** Text of the website in $lang (null = language of the current request) */
    public static function site(string $text, ?string $lang = null, array $params = []): string
    {
        $lang ??= Ports::texts()->currentLanguage();

        return self::format(self::lookup('site', $text, $lang), $params);
    }

    /** Text of the admin in the language of the user */
    public static function admin(string $text, array $params = []): string
    {
        $lang = Ports::registered() ? Ports::texts()->adminLanguage() : 'de';

        return self::format(self::lookup('admin', $text, $lang), $params);
    }

    /** @return list<string> languages with a translation of the website texts (besides German) */
    public static function siteLanguages(): array
    {
        return array_map(static fn (string $f): string => basename($f, '.php'), glob(dirname(__DIR__) . '/lang/site/*.php') ?: []);
    }

    private static function lookup(string $area, string $text, string $lang): string
    {
        $lang = strtolower($lang);
        foreach (array_unique([$lang, substr($lang, 0, 2)]) as $code) {
            if ('de' === $code) {
                return $text;
            }
            $map = self::$files["$area/$code"] ??= self::load($area, $code);
            if (isset($map[$text]) && '' !== $map[$text]) {
                return $map[$text];
            }
        }

        return $text;
    }

    /** @return array<string, string> */
    private static function load(string $area, string $code): array
    {
        if (!preg_match('~^[a-z]{2}(?:-[a-z]{2})?$~', $code)) {
            return [];
        }
        $file = dirname(__DIR__) . "/lang/$area/$code.php";
        $map = is_file($file) ? include $file : [];

        return is_array($map) ? $map : [];
    }

    private static function format(string $text, array $params): string
    {
        if ([] === $params) {
            return $text;
        }
        $r = [];
        foreach ($params as $k => $v) {
            $r['{' . $k . '}'] = (string) $v;
        }

        return strtr($text, $r);
    }
}
