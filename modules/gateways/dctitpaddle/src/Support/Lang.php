<?php

declare(strict_types=1);

namespace DCTIT\Paddle\Support;

/** Texts for customers, from lang/. English is used for anything a language doesn't have. */
final class Lang
{
    /** @var array<string,string>|null */
    private static ?array $strings = null;

    public static function get(string $key, string|int|float ...$values): string
    {
        self::$strings ??= self::load();
        $text = self::$strings[$key] ?? $key;

        return $values === [] ? $text : vsprintf($text, $values);
    }

    /** @return array<string,string> For a template. */
    public static function all(): array
    {
        return self::$strings ??= self::load();
    }

    /** Ready to print in HTML. */
    public static function html(string $key, string|int|float ...$values): string
    {
        return htmlspecialchars(self::get($key, ...$values), ENT_QUOTES);
    }

    private static function load(): array
    {
        $directory = dirname(__DIR__, 2) . '/lang/';
        $language  = strtolower((string) ($_SESSION['Language'] ?? $GLOBALS['CONFIG']['Language'] ?? 'english'));
        $file      = $directory . preg_replace('/[^a-z-]/', '', $language) . '.php';
        $english   = require $directory . 'english.php';

        return is_file($file) ? array_merge($english, require $file) : $english;
    }
}
