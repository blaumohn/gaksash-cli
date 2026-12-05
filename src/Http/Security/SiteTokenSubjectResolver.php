<?php

namespace App\Http\Security;

use App\Http\SiteDefinition;
use App\Http\SiteHtmlCache;

/**
 * Ein Token-Profil hat eine Seite, wenn für mindestens eine Token-Seite
 * der Site-Definition und eine Sprache das private Artefakt vorliegt.
 */
final class SiteTokenSubjectResolver implements TokenSubjectResolver
{
    /** @param list<string> $langs Sprachen aus CONTENT_LANGS */
    public function __construct(
        private readonly SiteDefinition $site,
        private readonly SiteHtmlCache $htmlCache,
        private readonly array $langs,
    ) {}

    /**
     * @throws \InvalidArgumentException bei ungültigem Profilnamen; die
     *     Namensprüfung kommt vor der Frage, ob eine Seite besteht
     */
    public function exists(string $profile): bool
    {
        if (!TokenService::isValidProfile($profile)) {
            throw new \InvalidArgumentException(
                "Profilname ungültig: '{$profile}'."
            );
        }
        foreach ($this->site->tokenPages() as $page) {
            foreach ($this->langs as $lang) {
                $path = self::artifactPath(
                    $page['private_artifact'],
                    $profile,
                    $lang
                );
                if ($this->htmlCache->getPageHtml($path) !== null) {
                    return true;
                }
            }
        }
        return false;
    }

    /** Artefaktpfad aus dem Muster private_artifact. */
    public static function artifactPath(
        string $pattern,
        string $profile,
        string $lang
    ): string {
        return strtr(
            $pattern,
            ['{profile}' => $profile, '{lang}' => $lang]
        );
    }
}
