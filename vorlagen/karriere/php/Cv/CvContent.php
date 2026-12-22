<?php

namespace Vorlage\Karriere\Cv;

use Gaksash\Runtime\Lang\I18nResourceInterface;
use Gaksash\Runtime\Lang\LanguageProjection;

final class CvContent implements I18nResourceInterface
{
    /** @param list<string> $availableLanguages */
    public function __construct(
        private array $data,
        private array $availableLanguages,
    ) {}

    public function forLanguage(string $language): array
    {
        return (new LanguageProjection($language, $this->availableLanguages))
            ->apply($this->data);
    }
}
