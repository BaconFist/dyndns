<?php

declare(strict_types=1);

namespace Baconfist\Dyndns\I18n;

use Symfony\Component\Translation\Translator;

/**
 * Process-wide translator that reloads catalogues from disk + DB without restarting PHP.
 */
final class LiveTranslator
{
    private Translator $translator;

    private string $locale;

    /** @var list<string> */
    private array $availableLocales = [];

    /**
     * @param list<string> $configuredLocales
     */
    public function __construct(
        private readonly string $basePath,
        private readonly string $defaultLocale,
        private readonly array $configuredLocales,
        private readonly TranslationCatalog $catalog,
    ) {
        $this->locale = $defaultLocale;
        $this->reload();
    }

    public function reload(): void
    {
        $this->availableLocales = $this->catalog->availableLocales($this->configuredLocales);
        $this->translator = TranslatorFactory::create(
            $this->basePath,
            $this->defaultLocale,
            $this->catalog->allOverrides(),
        );
        $this->translator->setLocale($this->locale);
    }

    public function setLocale(string $locale): void
    {
        $this->locale = $locale;
        $this->translator->setLocale($locale);
    }

    public function getLocale(): string
    {
        return $this->locale;
    }

    /**
     * @param array<string, string|int|float> $parameters
     */
    public function trans(string $id, array $parameters = [], ?string $domain = null, ?string $locale = null): string
    {
        return $this->translator->trans($id, $parameters, $domain, $locale);
    }

    /**
     * @return list<string>
     */
    public function availableLocales(): array
    {
        return $this->availableLocales;
    }

    public function isAvailable(string $locale): bool
    {
        return in_array($locale, $this->availableLocales, true);
    }
}
