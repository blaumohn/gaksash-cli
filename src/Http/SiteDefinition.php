<?php

namespace App\Http;

use RuntimeException;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

final class SiteDefinition
{
    /**
     * @param list<array{
     *     path: string, artifact: string, token_view: bool
     * }> $pages
     */
    private function __construct(private readonly array $pages)
    {
    }

    /**
     * @param string $templateRoot aufgelöste Vorlagenwurzel (site.yaml)
     * @param string $appRoot App-Root (Schema des Gerüsts)
     */
    public static function load(
        string $templateRoot,
        string $appRoot
    ): self {
        $sitePath = Path::join($templateRoot, 'build', 'site.yaml');
        $schemaPath = Path::join(
            $appRoot,
            'src/resources/schemas/site.schema.json'
        );
        if (!is_file($sitePath)) {
            throw new RuntimeException(
                "Site-Definition fehlt: {$sitePath}"
            );
        }

        try {
            $data = Yaml::parseFile(
                $sitePath,
                Yaml::PARSE_OBJECT_FOR_MAP
            );
        } catch (ParseException $e) {
            throw new RuntimeException(
                "Site-Definition: YAML-Fehler ({$sitePath}): "
                    . $e->getMessage(),
                0,
                $e
            );
        }

        $errors = (new SchemaValidator($schemaPath))->validate($data);
        if ($errors !== []) {
            throw new RuntimeException(
                "Site-Definition ungültig ({$sitePath}): "
                    . implode('; ', $errors)
            );
        }

        $pages = [];
        foreach ($data->pages as $page) {
            $path = $page->path;
            $artifact = $page->artifact;
            if (isset($pages[$path])) {
                throw new RuntimeException(
                    "Site-Definition: Doppelter Pfad {$path} "
                        . "({$sitePath})"
                );
            }
            if (
                str_contains($artifact, '{slug}')
                && !str_contains($path, '{slug}')
            ) {
                throw new RuntimeException(
                    "Site-Definition: {slug} fehlt im Pfad {$path} "
                        . "({$sitePath})"
                );
            }
            $pages[$path] = [
                'path' => $path,
                'artifact' => $artifact,
                'token_view' => $page->token_view ?? false,
            ];
        }

        return new self(array_values($pages));
    }

    /** @return list<array{path: string, artifact: string, token_view: bool}> */
    public function pages(): array
    {
        return $this->pages;
    }
}
