<?php

declare(strict_types=1);

namespace App\Setup;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Translation\Loader\YamlFileLoader;
use Symfony\Component\Translation\Translator;

/** Pre-Kernel presentation adapter. Never persist a form draft or reflect secrets. */
final class SetupForm
{
    public static function text(string $key, ?string $locale = null): string
    {
        if (str_starts_with($key, 'setup.documents.')) {
            return DocumentStorageSetup::text($key, $locale);
        }
        $locale ??= Request::createFromGlobals()->getPreferredLanguage(['en', 'fr']) ?? 'en';
        $translator = new Translator(in_array($locale, ['en', 'fr'], true) ? $locale : 'en');
        $translator->setFallbackLocales(['en']);
        $translator->addLoader('yaml', new YamlFileLoader());
        foreach (['en', 'fr'] as $language) {
            $translator->addResource('yaml', dirname(__DIR__, 2).'/translations/setup_form.'.$language.'.yaml', $language, 'setup_form');
        }
        return $translator->trans('setup.form.'.$key, [], 'setup_form');
    }

    /** @param list<string> $fields */
    public static function check(string $key, array $fields, callable $validate): mixed
    {
        try {
            return $validate();
        } catch (SetupFormError $error) {
            throw $error;
        } catch (\InvalidArgumentException $error) {
            throw new SetupFormError($key, $fields, $error);
        }
    }

    public static function submitted(array $values, string $key, string $default = ''): string
    {
        $value = $values[$key] ?? $default;
        if (!is_string($value)) {
            throw new SetupFormError('invalid_value', [$key]);
        }
        return $value;
    }

    public static function displayValue(array $values, string $key, string $default, string $type = 'text'): string
    {
        if (in_array($type, ['password', 'file'], true)) {
            return '';
        }
        $value = $values[$key] ?? $default;
        return is_string($value) ? $value : '';
    }
}
