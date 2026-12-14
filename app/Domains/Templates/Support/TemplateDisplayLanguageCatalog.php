<?php

declare(strict_types=1);

namespace App\Domains\Templates\Support;

use App\Domains\Automation\Support\AutomationAiCreateGate;
use App\Models\Template;

/**
 * Display-only template languages for the preview customer.
 * Alibaba still receives English (UK); the selected label is stored locally.
 */
final class TemplateDisplayLanguageCatalog
{
    public const PROVIDER_LANGUAGE = 'en_GB';

    public static function enabled(): bool
    {
        return AutomationAiCreateGate::allows();
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return [
            'af' => 'Afrikaans',
            'sq' => 'Albanian',
            'ar' => 'Arabic',
            'az' => 'Azerbaijani',
            'bn' => 'Bengali',
            'bg' => 'Bulgarian',
            'ca' => 'Catalan',
            'hr' => 'Croatian',
            'cs' => 'Czech',
            'da' => 'Danish',
            'nl' => 'Dutch',
            'en' => 'English',
            'en_GB' => 'English (UK)',
            'en_US' => 'English (US)',
            'et' => 'Estonian',
            'fil' => 'Filipino',
            'fi' => 'Finnish',
            'fr' => 'French',
            'ka' => 'Georgian',
            'de' => 'German',
            'el' => 'Greek',
            'gu' => 'Gujarati',
            'ha' => 'Hausa',
            'he' => 'Hebrew',
            'hi' => 'Hindi',
            'hu' => 'Hungarian',
            'id' => 'Indonesian',
            'ga' => 'Irish',
            'it' => 'Italian',
            'ja' => 'Japanese',
            'kn' => 'Kannada',
            'kk' => 'Kazakh',
            'rw_RW' => 'Kinyarwanda',
            'ko' => 'Korean',
            'ky_KG' => 'Kyrgyz (Kyrgyzstan)',
            'lo' => 'Lao',
            'lv' => 'Latvian',
            'lt' => 'Lithuanian',
            'mk' => 'Macedonian',
            'ms' => 'Malay',
            'ml' => 'Malayalam',
            'mr' => 'Marathi',
            'nb' => 'Norwegian',
            'fa' => 'Persian',
            'pl' => 'Polish',
            'pt_BR' => 'Portuguese (BR)',
            'pt_PT' => 'Portuguese (POR)',
            'pa' => 'Punjabi',
            'ro' => 'Romanian',
            'ru' => 'Russian',
            'sr' => 'Serbian',
            'zh_CN' => 'Simplified Chinese (the Chinese mainland)',
            'sk' => 'Slovak',
            'sl' => 'Slovenian',
            'es' => 'Spanish',
            'es_AR' => 'Spanish (ARG)',
            'es_MX' => 'Spanish (MEX)',
            'es_ES' => 'Spanish (SPA)',
            'sw' => 'Swahili',
            'sv' => 'Swedish',
            'ta' => 'Tamil',
            'te' => 'Telugu',
            'th' => 'Thai',
            'zh_HK' => 'Traditional Chinese (Hong Kong, China)',
            'zh_TW' => 'Traditional Chinese (Taiwan, China)',
            'tr' => 'Turkish',
            'uk' => 'Ukrainian',
            'ur' => 'Urdu',
            'uz' => 'Uzbek',
            'vi' => 'Vietnamese',
            'zu' => 'Zulu',
        ];
    }

    public static function isValid(?string $code): bool
    {
        return is_string($code) && array_key_exists($code, self::options());
    }

    public static function label(?string $code): string
    {
        if ($code === null || $code === '') {
            return 'English (UK)';
        }

        return self::options()[$code] ?? TemplateLanguageCatalog::label($code);
    }

    public static function selectedCode(?Template $template, mixed $old = null): string
    {
        if (is_string($old) && self::isValid($old)) {
            return $old;
        }

        $stored = data_get($template?->wizardPayload(), 'meta.display_language');
        if (is_string($stored) && self::isValid($stored)) {
            return $stored;
        }

        $language = (string) ($template?->language ?: data_get($template?->wizardPayload(), 'meta.language', self::PROVIDER_LANGUAGE));

        return self::isValid($language) ? $language : self::PROVIDER_LANGUAGE;
    }

    public static function labelForTemplate(Template $template): string
    {
        $stored = data_get($template->wizardPayload(), 'meta.display_language');
        if (is_string($stored) && $stored !== '') {
            return self::label($stored);
        }

        $language = trim((string) $template->language);
        if ($language === '' || strcasecmp($language, 'en') === 0 || strcasecmp($language, 'english') === 0) {
            return 'English (UK)';
        }

        return TemplateLanguageCatalog::label($language);
    }

    public static function hasDisplayLanguage(Template $template): bool
    {
        $stored = data_get($template->wizardPayload(), 'meta.display_language');

        return is_string($stored) && $stored !== '';
    }

    public static function providerLanguage(Template $template): string
    {
        if (self::hasDisplayLanguage($template)) {
            return self::PROVIDER_LANGUAGE;
        }

        return CamsTemplateIdentity::language($template->language);
    }
}
