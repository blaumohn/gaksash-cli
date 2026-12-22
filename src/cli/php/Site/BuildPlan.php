<?php

namespace App\Cli\Site;

use App\Cli\ConfigValues;
use Gaksash\Runtime\Module\ModuleRegistry;
use Gaksash\Runtime\SchemaValidator;
use Gaksash\Runtime\SiteDefinition;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Build-Plan der Vorlage: welche Builder in welcher Reihenfolge laufen.
 * Quelle ist build/build-plan.yaml unter der gewählten Vorlagenwurzel.
 * Ein optionaler Einstieg autoload.php der Vorlage wird vor der Prüfung
 * der Renderer-Klassen eingebunden. public-Ausgaben der Befehle werden
 * beim Laden auf Form, Reservierung und Überschneidung geprüft, ihre
 * Inhaltsbindungen (schemas) auf Schemaname, Schemadatei und Pfad, ihre
 * Beobachtungspfade für den Dev-Server (watch) auf die Form. In argv
 * eines Befehls steht {template} für die aufgelöste Vorlagenwurzel.
 */
final class BuildPlan
{
    public const AUTOLOAD_FILE = ModuleRegistry::AUTOLOAD_FILE;

    /** Platzhalter in argv für die aufgelöste Vorlagenwurzel. */
    private const TEMPLATE_PLACEHOLDER = '{template}';

    /** Einstieg der App unter public/; kein public-Ziel trifft ihn. */
    private const APP_ENTRY_FILES = ['index.php', '.htaccess'];

    /**
     * Einträge in Dateireihenfolge: Renderer-Klasse oder Befehl.
     *
     * @param list<
     *     array{renderer: class-string<ContentRendererInterface>}
     *     |array{
     *         number: int, argv: list<string>, outputs: list<string>,
     *         public: list<PublicOutput>,
     *         bindings: list<ContentBinding>,
     *         watch: list<string>
     *     }
     * > $entries
     */
    private function __construct(
        private readonly array $entries,
        private readonly string $projectRoot,
        private readonly string $templateRoot
    ) {
    }

    /**
     * @param string $packageRoot Paketwurzel (Schema des Gerüsts)
     * @param string $projectRoot Projektwurzel (Ausgabe, Arbeitsordner)
     * @param string $templateRoot aufgelöste Vorlagenwurzel
     */
    public static function load(
        string $packageRoot,
        string $projectRoot,
        string $templateRoot
    ): self {
        $planPath = Path::join(
            $templateRoot,
            'build',
            'build-plan.yaml'
        );
        $schemaPath = Path::join(
            $packageRoot,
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
            $entries[] = self::entry(
                $entry,
                $index + 1,
                $planPath,
                $templateRoot
            );
        }
        self::checkPublicOverlaps($entries, $planPath);

        return new self($entries, $projectRoot, $templateRoot);
    }

    /**
     * Alle erklärten public-Ausgaben in Dateireihenfolge.
     *
     * @return list<PublicOutput>
     */
    public function publicOutputs(): array
    {
        $outputs = [];
        foreach ($this->entries as $entry) {
            foreach ($entry['public'] ?? [] as $public) {
                $outputs[] = $public;
            }
        }
        return $outputs;
    }

    /**
     * Erklärte watch-Pfade in Dateireihenfolge: Eintrag und Pfad
     * relativ zur Vorlagenwurzel, wie erklärt (Ordner mit /).
     *
     * @return list<array{number: int, path: string}>
     */
    public function watchPaths(): array
    {
        $paths = [];
        foreach ($this->entries as $entry) {
            foreach ($entry['watch'] ?? [] as $path) {
                $paths[] = [
                    'number' => $entry['number'],
                    'path' => $path,
                ];
            }
        }
        return $paths;
    }

    /**
     * @param list<array<string, mixed>> $entries
     */
    private static function checkPublicOverlaps(
        array $entries,
        string $planPath
    ): void {
        /** @var list<PublicOutput> $all */
        $all = array_merge(...array_map(
            static fn (array $entry): array => $entry['public'] ?? [],
            $entries
        ));
        $seen = [];
        foreach ($all as $output) {
            $earlier = self::firstOverlap($output, $seen);
            if ($earlier !== null) {
                throw new \RuntimeException(
                    "Build-Plan, Eintrag {$earlier->number}: "
                        . "public-Ausgabe {$earlier->path} "
                        . 'überschneidet sich mit Eintrag '
                        . "{$output->number}: {$output->path} "
                        . "({$planPath})"
                );
            }
            $seen[] = $output;
        }
    }

    /** @param list<PublicOutput> $seen */
    private static function firstOverlap(
        PublicOutput $output,
        array $seen
    ): ?PublicOutput {
        foreach ($seen as $earlier) {
            if ($output->overlaps($earlier)) {
                return $earlier;
            }
        }
        return null;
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
                    $this->projectRoot,
                    $this->templateRoot
                );
                continue;
            }
            $renderers[] = new CommandBuilder(
                $entry['number'],
                $entry['argv'],
                $entry['outputs'],
                $entry['public'],
                $config,
                $this->projectRoot,
                new CommandContentValidator(
                    $config,
                    $this->projectRoot,
                    $this->templateRoot,
                    $entry['number'],
                    $entry['bindings']
                )
            );
        }
        return $renderers;
    }

    /**
     * @param array<string, mixed> $entry
     * @return array{renderer: class-string<ContentRendererInterface>}
     *     |array{
     *         number: int, argv: list<string>, outputs: list<string>,
     *         public: list<PublicOutput>,
     *         bindings: list<ContentBinding>,
     *         watch: list<string>
     *     }
     */
    private static function entry(
        array $entry,
        int $number,
        string $planPath,
        string $templateRoot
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
        $public = [];
        foreach ($entry['command']['public'] ?? [] as $path) {
            $public[] = self::publicOutput($path, $number, $planPath);
        }
        $bindings = [];
        foreach ($entry['command']['schemas'] ?? [] as $binding) {
            $bindings[] = self::contentBinding(
                $binding,
                $number,
                $planPath,
                $templateRoot
            );
        }
        return [
            'number' => $number,
            'argv' => self::resolveArgv(
                array_values($entry['command']['argv']),
                $templateRoot
            ),
            'outputs' => $outputs,
            'public' => $public,
            'bindings' => $bindings,
            'watch' => self::commandWatch(
                $entry['command'],
                $number,
                $planPath
            ),
        ];
    }

    /**
     * @param list<string> $argv
     * @return list<string>
     */
    private static function resolveArgv(
        array $argv,
        string $templateRoot
    ): array {
        return str_replace(
            self::TEMPLATE_PLACEHOLDER,
            $templateRoot,
            $argv
        );
    }

    /**
     * @param array<string, mixed> $command
     * @return list<string>
     */
    private static function commandWatch(
        array $command,
        int $number,
        string $planPath
    ): array {
        $watch = [];
        foreach ($command['watch'] ?? [] as $path) {
            $watch[] = self::watchPath($path, $number, $planPath);
        }
        return $watch;
    }

    /**
     * Beobachtungspfad relativ zur Vorlagenwurzel, Form wie public;
     * die Existenz prüft erst template watch.
     */
    private static function watchPath(
        string $path,
        int $number,
        string $planPath
    ): string {
        $reason = PublicOutput::invalidReason($path);
        if ($reason !== null) {
            throw new \RuntimeException(
                "Build-Plan, Eintrag {$number}: watch-Pfad {$path} "
                    . "ungültig ({$reason}) ({$planPath})"
            );
        }
        return $path;
    }

    /** @param array{schema: string, content: string} $binding */
    private static function contentBinding(
        array $binding,
        int $number,
        string $planPath,
        string $templateRoot
    ): ContentBinding {
        $prefix = "Build-Plan, Eintrag {$number}: ";
        $schema = $binding['schema'];
        $content = $binding['content'];
        if (self::isInvalidSchemaName($schema)) {
            throw new \RuntimeException(
                "{$prefix}Schemaname ungültig: {$schema} ({$planPath})"
            );
        }
        $schemaPath = Path::join(
            $templateRoot,
            'build',
            'schemas',
            $schema
        );
        if (!is_file($schemaPath)) {
            throw new \RuntimeException(
                "{$prefix}Schema fehlt: {$schema} ({$planPath})"
            );
        }
        $reason = PublicOutput::invalidReason($content);
        if ($reason !== null) {
            throw new \RuntimeException(
                "{$prefix}Inhaltspfad ungültig ({$reason}): "
                    . "{$content} ({$planPath})"
            );
        }
        return new ContentBinding(
            $schema,
            $content,
            str_ends_with($content, '/')
        );
    }

    private static function isInvalidSchemaName(string $name): bool
    {
        return str_contains($name, '/')
            || str_contains($name, '\\')
            || $name === '.'
            || $name === '..';
    }

    private static function publicOutput(
        string $path,
        int $number,
        string $planPath
    ): PublicOutput {
        $reason = PublicOutput::invalidReason($path);
        if ($reason !== null) {
            throw new \RuntimeException(
                "Build-Plan, Eintrag {$number}: public-Ausgabe "
                    . "ungültig ({$reason}): {$path} ({$planPath})"
            );
        }
        $output = PublicOutput::fromValid($number, $path);
        $first = mb_strtolower($output->segments[0], 'UTF-8');
        $reserved = in_array($first, self::APP_ENTRY_FILES, true);
        foreach (SiteDefinition::RESERVED_PATHS as $route) {
            $reserved = $reserved || $output->coversRoute($route);
        }
        if ($reserved) {
            throw new \RuntimeException(
                "Build-Plan, Eintrag {$number}: public-Ausgabe "
                    . "reserviert: {$path} ({$planPath})"
            );
        }
        return $output;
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
