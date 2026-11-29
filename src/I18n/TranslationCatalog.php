<?php

declare(strict_types=1);

namespace Baconfist\Dyndns\I18n;

use Baconfist\Dyndns\Database\Database;
use Baconfist\Dyndns\Support\AppError;
use Symfony\Component\Yaml\Yaml;

/**
 * Bundled catalogues on disk + admin overrides in SQLite (no runtime files outside the DB).
 */
final class TranslationCatalog
{
    public function __construct(
        private readonly string $basePath,
        private readonly Database $db,
    ) {
    }

    public function bundledDir(): string
    {
        return $this->basePath . '/resources/translations';
    }

    /**
     * Write override YAML to a temp file for Symfony's YamlFileLoader, then keep content in DB.
     * LiveTranslator uses loadOverridesInto() instead for in-memory loading.
     *
     * @return list<string>
     */
    public function availableLocales(array $configured): array
    {
        $found = $configured;
        foreach (glob($this->bundledDir() . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
            $locale = basename($dir);
            if (is_file($dir . '/messages.yaml') && !in_array($locale, $found, true)) {
                $found[] = $locale;
            }
        }
        foreach ($this->db->fetchAll('SELECT locale FROM translation_catalogs') as $row) {
            if (!in_array($row['locale'], $found, true)) {
                $found[] = $row['locale'];
            }
        }
        sort($found);

        return $found;
    }

    /**
     * @return list<array{locale:string,source:string,bytes:int,mtime:string}>
     */
    public function listCatalogs(): array
    {
        $rows = [];
        $overrides = [];
        foreach ($this->db->fetchAll('SELECT locale, content, updated_at FROM translation_catalogs') as $row) {
            $overrides[$row['locale']] = $row;
        }

        foreach ($this->availableLocales([]) as $locale) {
            if (isset($overrides[$locale])) {
                $rows[] = [
                    'locale' => $locale,
                    'source' => 'database',
                    'bytes' => strlen($overrides[$locale]['content']),
                    'mtime' => $overrides[$locale]['updated_at'],
                ];
                continue;
            }
            $bundled = $this->bundledDir() . '/' . $locale . '/messages.yaml';
            if (is_file($bundled)) {
                $rows[] = [
                    'locale' => $locale,
                    'source' => 'bundled',
                    'bytes' => (int) filesize($bundled),
                    'mtime' => gmdate('Y-m-d H:i:s', (int) filemtime($bundled)),
                ];
            }
        }

        return $rows;
    }

    /**
     * @throws AppError
     */
    public function saveUpload(string $locale, string $yamlContents): void
    {
        $locale = strtolower(trim($locale));
        if (!preg_match('/^[a-z]{2}(?:-[a-z]{2})?$/', $locale)) {
            throw AppError::create(
                'i18n.bad_locale',
                'Invalid locale code: "{locale}"',
                ['locale' => $locale],
                [
                    'Use a short code like en, de, or fr',
                    'Optionally region: en-us, pt-br',
                ],
            );
        }

        try {
            $parsed = Yaml::parse($yamlContents);
        } catch (\Throwable $e) {
            throw AppError::create(
                'i18n.bad_yaml',
                'YAML could not be parsed: {error}',
                ['error' => $e->getMessage()],
                [
                    'Validate the file with a YAML linter',
                    'Start from a download of the current en/de catalogue',
                ],
            );
        }

        if (!is_array($parsed)) {
            throw AppError::create(
                'i18n.empty',
                'Translation file must be a YAML mapping of keys',
                [],
                ['Copy resources/translations/en/messages.yaml as a template'],
            );
        }

        $this->db->query(
            'INSERT INTO translation_catalogs (locale, content, updated_at) VALUES (:l, :c, datetime(\'now\'))
             ON CONFLICT(locale) DO UPDATE SET content = excluded.content, updated_at = excluded.updated_at',
            ['l' => $locale, 'c' => $yamlContents],
        );
    }

    public function deleteOverride(string $locale): void
    {
        $this->db->query('DELETE FROM translation_catalogs WHERE locale = :l', ['l' => $locale]);
    }

    public function readContents(string $locale, bool $preferOverride = true): ?string
    {
        if ($preferOverride) {
            $row = $this->db->fetchOne(
                'SELECT content FROM translation_catalogs WHERE locale = :l',
                ['l' => $locale],
            );
            if ($row !== null) {
                return $row['content'];
            }
        }

        $bundled = $this->bundledDir() . '/' . $locale . '/messages.yaml';
        if (is_file($bundled)) {
            return (string) file_get_contents($bundled);
        }

        $row = $this->db->fetchOne(
            'SELECT content FROM translation_catalogs WHERE locale = :l',
            ['l' => $locale],
        );

        return $row['content'] ?? null;
    }

    /**
     * @return array<string, string> locale => yaml contents
     */
    public function allOverrides(): array
    {
        $out = [];
        foreach ($this->db->fetchAll('SELECT locale, content FROM translation_catalogs') as $row) {
            $out[$row['locale']] = $row['content'];
        }

        return $out;
    }
}
