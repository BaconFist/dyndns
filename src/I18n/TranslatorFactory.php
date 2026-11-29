<?php

declare(strict_types=1);

namespace Baconfist\Dyndns\I18n;

use Symfony\Component\Translation\Loader\ArrayLoader;
use Symfony\Component\Translation\Loader\YamlFileLoader;
use Symfony\Component\Translation\Translator;
use Symfony\Component\Yaml\Yaml;

/**
 * Builds a Symfony Translator from bundled YAML files + DB overrides.
 */
final class TranslatorFactory
{
    /**
     * @param array<string, string> $dbOverrides locale => yaml string
     */
    public static function create(
        string $basePath,
        string $defaultLocale,
        array $dbOverrides = [],
    ): Translator {
        $translator = new Translator($defaultLocale);
        $translator->addLoader('yaml', new YamlFileLoader());
        $translator->addLoader('array', new ArrayLoader());

        $dir = $basePath . '/resources/translations';
        if (is_dir($dir)) {
            foreach (glob($dir . '/*', GLOB_ONLYDIR) ?: [] as $localeDir) {
                $locale = basename($localeDir);
                $file = $localeDir . '/messages.yaml';
                if (is_file($file)) {
                    $translator->addResource('yaml', $file, $locale, 'messages');
                }
            }
        }

        foreach ($dbOverrides as $locale => $yaml) {
            try {
                $parsed = Yaml::parse($yaml);
            } catch (\Throwable) {
                continue;
            }
            if (!is_array($parsed)) {
                continue;
            }
            // Flatten nested YAML into dot keys for Symfony catalogues
            $flat = self::flatten($parsed);
            $translator->addResource('array', $flat, $locale, 'messages');
        }

        return $translator;
    }

    /**
     * @param array<mixed> $data
     * @return array<string, string>
     */
    private static function flatten(array $data, string $prefix = ''): array
    {
        $out = [];
        foreach ($data as $key => $value) {
            $path = $prefix === '' ? (string) $key : $prefix . '.' . $key;
            if (is_array($value)) {
                $out += self::flatten($value, $path);
            } else {
                $out[$path] = (string) $value;
            }
        }

        return $out;
    }
}
