<?php

namespace App\Cli\Site;

use App\Cli\ConfigValues;
use App\Http\SchemaValidator;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Build-Plan der Vorlage: welche Builder in welcher Reihenfolge laufen.
 * Quelle ist src/resources/build/build-plan.yaml.
 */
final class BuildPlan
{
    /** @param list<class-string<ContentRendererInterface>> $rendererClasses */
    private function __construct(
        private readonly array $rendererClasses,
        private readonly string $rootPath
    ) {}

    public static function load(string $rootPath): self
    {
        $planPath = Path::join($rootPath, 'src', 'resources', 'build', 'build-plan.yaml');
        $schemaPath = Path::join($rootPath, 'src', 'resources', 'schemas', 'build-plan.schema.json');

        if (!is_file($planPath)) {
            throw new \RuntimeException("Build-Plan fehlt: {$planPath}");
        }

        try {
            $data = Yaml::parseFile($planPath);
        } catch (ParseException $e) {
            throw new \RuntimeException("Build-Plan: YAML-Fehler ({$planPath}): " . $e->getMessage(), 0, $e);
        }

        $errors = (new SchemaValidator($schemaPath))->validate($data);
        if ($errors !== []) {
            throw new \RuntimeException("Build-Plan ungültig ({$planPath}): " . implode('; ', $errors));
        }

        $classes = [];
        foreach ($data['builders'] as $index => $entry) {
            $classes[] = self::rendererClass($entry['renderer'], $index + 1, $planPath);
        }

        return new self($classes, $rootPath);
    }

    /** @return ContentRendererInterface[] */
    public function renderers(ConfigValues $config): array
    {
        $renderers = [];
        foreach ($this->rendererClasses as $class) {
            $renderers[] = new $class($config, $this->rootPath);
        }
        return $renderers;
    }

    /** @return class-string<ContentRendererInterface> */
    private static function rendererClass(string $class, int $number, string $planPath): string
    {
        if (!class_exists($class)) {
            throw new \RuntimeException(
                "Build-Plan, Eintrag {$number}: Renderer-Klasse unbekannt: {$class} ({$planPath})"
            );
        }
        if (!is_subclass_of($class, ContentRendererInterface::class)) {
            throw new \RuntimeException(
                "Build-Plan, Eintrag {$number}: {$class} implementiert ContentRendererInterface nicht ({$planPath})"
            );
        }
        return $class;
    }
}
