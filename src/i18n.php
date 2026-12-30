<?php

declare(strict_types=1);

/**
 * Keeps the strings of the active language, replacing them when a new set is given.
 *
 * @param ?array<string, string> $load
 *
 * @return array<string, string>
 */
function translations(?array $load = null): array
{
    static $strings = [];

    return $strings = $load ?? $strings;
}

/**
 * Translates a key and fills its {placeholders}.
 *
 * @param array<string, string|int> $params
 */
function t(string $key, array $params = []): string
{
    $text = translations()[$key] ?? $key;

    foreach ($params as $name => $value) {
        $text = str_replace("{{$name}}", (string) $value, $text);
    }

    return $text;

}

/**
 * Translates a key and escapes it for HTML.
 *
 * @param array<string, string|int> $params
 */
function e(string $key, array $params = []): string
{
    return htmlspecialchars(t($key, $params));
}

/**
 * Reads the languages bundled by the build.
 *
 * @return array<string, array<string, string>>
 */
function availableLanguages(): array
{
    $languages = json_decode(PHEDITOR_LANGUAGES, true, 512, JSON_THROW_ON_ERROR);

    return ['en' => $languages['en']] + $languages;
}

/**
 * Picks the first available language of the preferences, which may be Accept-Language lists.
 *
 * @param array<string, array<string, string>> $languages
 */
function detectLanguage(array $languages, string ...$preferences): string
{
    foreach ($preferences as $preference) {
        foreach (explode(',', $preference) as $item) {
            $code = strtolower(substr(trim($item), 0, 2));


            if (isset($languages[$code])) {
                return $code;
            }
        }
    }

    return 'en';
}

/**
 * Builds the language selector.
 *
 * @param array<string, array<string, string>> $languages
 */
function languagePicker(array $languages, string $current): string
{
    $options = '';

    foreach ($languages as $code => $strings) {
        $selected = $code === $current ? ' selected' : '';
        $options .= "<option value=\"{$code}\"{$selected}>" . htmlspecialchars($strings['_name']) . '</option>';
    }

    return '<select class="locale" id="locale" name="lang" aria-label="' . e('language') . '">' . $options . '</select>';
}

/**
 * Builds the language selector as a form that can also be submitted without JavaScript.
 *
 * @param array<string, array<string, string>> $languages
 */
function languageForm(array $languages, string $current): string
{
    return '<form method="get" class="language-form">' . languagePicker($languages, $current)
        . '<noscript><button type="submit">' . e('change') . '</button></noscript></form>';
}