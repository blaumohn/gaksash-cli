<?php

namespace App\Cli\Token;

use Gaksash\Runtime\SiteDefinition;
use Gaksash\Runtime\SiteHtmlCache;
use Gaksash\Runtime\Runtime\RuntimeAtomicWriter;
use Gaksash\Runtime\Runtime\RuntimeLockRunner;
use Gaksash\Runtime\Security\SiteTokenSubjectResolver;
use Gaksash\Runtime\Security\TokenIssuanceService;
use Gaksash\Runtime\Security\TokenService;
use Gaksash\Runtime\Storage\FileStorage;

final class LocalTokenCli
{
    /**
     * Token-Ausgabe; Vorlagen-, Laufzeitwurzel und Sprachen braucht
     * der Resolver, der das private Artefakt des Profils sucht.
     *
     * @param string $templateRoot aufgelöste Vorlagenwurzel (site.yaml)
     * @param string $runtimeRoot Paketwurzel der Laufzeit (Site-Schema)
     * @param list<string> $langs Sprachen aus CONTENT_LANGS
     * @return non-empty-string Klartext-Token
     */
    public function add(
        string $appRoot,
        string $templateRoot,
        string $runtimeRoot,
        array $langs,
        string $profile,
        ?int $expiresAt,
        ?string $label = null
    ): string {
        $resolver = new SiteTokenSubjectResolver(
            SiteDefinition::load($templateRoot, $runtimeRoot),
            $this->htmlCache($appRoot),
            $langs
        );
        $service = new TokenIssuanceService(
            $resolver,
            $this->tokenService($appRoot)
        );
        return $service->add($profile, $expiresAt, $label);
    }

    /** @return list<array{hash: string, label: string|null, created_at: int, expires_at: int|null}> */
    public function list(string $appRoot, string $profile): array
    {
        return $this->tokenService($appRoot)->list($profile);
    }

    public function revoke(string $appRoot, string $profile, string $identifier): int
    {
        return $this->tokenService($appRoot)->revoke($profile, $identifier);
    }

    private function htmlCache(string $appRoot): SiteHtmlCache
    {
        return new SiteHtmlCache(new FileStorage(), $appRoot . '/var/cache/html');
    }

    private function tokenService(string $appRoot): TokenService
    {
        $lockRunner = new RuntimeLockRunner($appRoot . '/var/state/locks');
        $writer = new RuntimeAtomicWriter();
        return new TokenService(new FileStorage(), $lockRunner, $writer, $appRoot . '/var/state/tokens');
    }
}
