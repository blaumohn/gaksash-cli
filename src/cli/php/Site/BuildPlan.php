<?php

namespace App\Cli\Site;

use App\Cli\ConfigValues;
use App\Http\SchemaValidator;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Build-Plan der Vorlage: welche Builder in welcher Reihenfolge laufen.
 * Quelle ist build/build-plan.yaml unter der gewählten Vorlagenwurzel.
 * Ein optionaler Einstieg autoload.php der Vorlage wird vor der Prüfung
 * der Renderer-Klassen eingebunden.
 */
final class BuildPlan
{
    public const AUTOLOAD_FILE = 'autoload.php';

    /**
     * Einträge in Dateireihenfolge: Renderer-Klasse oder Befehl.
     *
     * @param list<
     *     array{renderer: class-string<ContentRendererInterface>}
     *     |array{
     *         number: int, argv: list<string>, outputs: list<string>
     *     }
     * > $entries
     */
    private function __construct(
        private readonly array $entries,
        private readonly string $rootPath,
        private readonly string $templateRoot
    ) {
    }

    /**
     * @param string $rootPath App-Root (Ausgabe, Arbeitsordner)
     * @param string $templateRoot aufgelöste Vorlagenwurzel
     */
    public static function load(
        string $rootPath,
        string $templateRoot
    ): self {
        $planPath = Path::join(
            $templateRoot,
            'build',
            'build-plan.yaml'
        );
        $schemaPath = Path::join(
            $rootPath,
            'src',
            'resources',
            'schemas',
            'build-plan.schema.json'
        );

        if (!is_file($planPath)) {
            throw new \RuntimeException(
                "Build-Plan fehlt: {$planPath}"
            );
        }

        try {
            $data = Yaml::parseFile($planPath);
        } catch (ParseException $e) {
            throw new \RuntimeException(
                "Build-Plan: YAML-Fehler ({$planPath}): "
                    . $e->getMessage(),
                0,
                $e
            );
        }

        $errors = (new SchemaValidator($schemaPath))->validate($data);
        if ($errors !== []) {
            throw new \RuntimeException(
                "Build-Plan ungültig ({$planPath}): "
                    . implode('; ', $errors)
            );
        }

        self::loadTemplateAutoload($templateRoot);

        $entries = [];
        foreach ($data['builders'] as $index => $entry) {
            $entries[] = self::entry($entry, $index + 1, $planPath);
        }

        return new self($entries, $rootPath, $templateRoot);
    }

    private static function loadTemplateAutoload(
        string $templateRoot
    ): void {
        $autoload = Path::join($templateRoot, self::AUTOLOAD_FILE);
        if (is_file($autoload)) {
            require_once $autoload;
        }
    }

    /** @return ContentRendererInterface[] */
    public function renderers(ConfigValues $config): array
    {
        $renderers = [];
        foreach ($this->entries as $entry) {
            if (isset($entry['renderer'])) {
                $class = $entry['renderer'];
                $renderers[] = new $class(
                    $config,
                    $this->rootPath,
                    $this->templateRoot
                );
                continue;
            }
            $renderers[] = new CommandBuilder(
                $entry['number'],
                $entry['argv'],
                $entry['outputs'],
                $config,
                $this->rootPath
            );
        }
        return $renderers;
    }

    /**
     * @param array<string, mixed> $entry
     * @return array{renderer: class-string<ContentRendererInterface>}
     *     |array{
     *         number: int, argv: list<string>, outputs: list<string>
     *     }
     */
    private static function entry(
        array $entry,
        int $number,
        string $planPath
    ): array {
        if (isset($entry['renderer'])) {
            $class = self::rendererClass(
                $entry['renderer'],
                $number,
                $planPath
            );
            return ['renderer' => $class];
        }
        $outputs = array_values($entry['command']['outputs']);
        foreach ($outputs as $output) {
            self::checkOutput($output, $number, $planPath);
        }
        return [
            'number' => $number,
            'argv' => array_values($entry['command']['argv']),
            'outputs' => $outputs,
        ];
    }

    private static function checkOutput(
        string $output,
        int $number,
        string $planPath
    ): void {
        $segments = preg_split('#[/\\\\]#', $output) ?: [];
        if (
            Path::isAbsolute($output)
            || in_array('..', $segments, true)
        ) {
            throw new \RuntimeException(
                "Build-Plan, Eintrag {$number}: Ausgabe ungültig "
                    . "(absolut oder mit ..): {$output} ({$planPath})"
            );
        }
    }

    /** @return class-string<ContentRendererInterface> */
    private static function rendererClass(
        string $class,
        int $number,
        string $planPath
    ): string {
        if (!class_exists($class)) {
            throw new \RuntimeException(
                "Build-Plan, Eintrag {$number}: Renderer-Klasse "
                    . "unbekannt: {$class} ({$planPath})"
            );
        }
        if (!is_subclass_of($class, ContentRendererInterface::class)) {
            throw new \RuntimeException(
                "Build-Plan, Eintrag {$number}: {$class} implementiert "
                    . "ContentRendererInterface nicht ({$planPath})"
            );
        }
        return $class;
    }
}
