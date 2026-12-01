<?php

namespace App\Cli\Site;

use App\Cli\ConfigValues;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Prüft die Inhaltsdateien, die ein Befehl im Build-Plan an Schemas
 * der Vorlage bindet (V3), vor dem ersten Builder. Jede Datei muss
 * YAML mit einem Mapping auf oberster Ebene sein und ihr Schema
 * erfüllen; eine erklärte, aber fehlende Datei ist ein Fehler.
 */
final class CommandContentValidator extends BaseSchemaValidator
{
    /**
     * @param int $number Eintragsnummer im Build-Plan
     * @param list<ContentBinding> $bindings
     */
    public function __construct(
        ConfigValues $config,
        string $rootPath,
        string $templateRoot,
        private readonly int $number,
        private readonly array $bindings
    ) {
        parent::__construct($config, $rootPath, $templateRoot);
    }

    public function validateContent(OutputInterface $output): bool
    {
        $allValid = true;
        foreach ($this->bindings as $binding) {
            if (!$this->validateBinding($binding, $output)) {
                $allValid = false;
            }
        }
        return $allValid;
    }

    /** @return list<string> */
    public function schemaNames(): array
    {
        $names = array_map(
            static fn (ContentBinding $binding): string =>
                $binding->schema,
            $this->bindings
        );
        return array_values(array_unique($names));
    }

    private function validateBinding(
        ContentBinding $binding,
        OutputInterface $output
    ): bool {
        $files = $this->bindingFiles($binding, $output);
        if ($files === null) {
            return false;
        }
        $valid = true;
        foreach ($files as $file) {
            if (!$this->validateFile($file, $binding, $output)) {
                $valid = false;
            }
        }
        return $valid;
    }

    /** @return list<string>|null Dateien, null nach Fehlermeldung */
    private function bindingFiles(
        ContentBinding $binding,
        OutputInterface $output
    ): ?array {
        $path = Path::join(
            $this->resolveContentBase(),
            $binding->content
        );
        if (!$binding->isDir) {
            if (is_file($path)) {
                return [$path];
            }
            $this->fail(
                $binding,
                "erklärter Inhalt fehlt: {$path}",
                $output
            );
            return null;
        }
        return $this->dirFiles($path, $binding, $output);
    }

    /** @return list<string>|null */
    private function dirFiles(
        string $dir,
        ContentBinding $binding,
        OutputInterface $output
    ): ?array {
        if (!is_dir($dir)) {
            $this->fail(
                $binding,
                "erklärter Inhaltsordner fehlt: {$dir}/",
                $output
            );
            return null;
        }
        $files = $this->yamlFilesIn($dir);
        if ($files === []) {
            $this->fail(
                $binding,
                "erklärter Inhaltsordner ohne Datei *.yaml: {$dir}/",
                $output
            );
            return null;
        }
        return $files;
    }

    /** @return list<string> Dateien *.yaml direkt in $dir, sortiert */
    private function yamlFilesIn(string $dir): array
    {
        $files = [];
        foreach (scandir($dir) ?: [] as $entry) {
            $path = Path::join($dir, $entry);
            if (str_ends_with($entry, '.yaml') && is_file($path)) {
                $files[] = $path;
            }
        }
        sort($files);
        return $files;
    }

    private function validateFile(
        string $path,
        ContentBinding $binding,
        OutputInterface $output
    ): bool {
        try {
            $data = Yaml::parseFile($path);
        } catch (ParseException $e) {
            $this->fail(
                $binding,
                "YAML-Fehler in {$path}: " . $e->getMessage(),
                $output
            );
            return false;
        }
        if (!is_array($data) || array_is_list($data)) {
            $this->fail(
                $binding,
                "kein Mapping auf oberster Ebene: {$path}",
                $output
            );
            return false;
        }
        if (!$this->checkValid($data, $binding->schema, $output)) {
            $this->fail($binding, "Schemaverstoß: {$path}", $output);
            return false;
        }
        $output->writeln("{$this->label($binding)}: {$path} OK");
        return true;
    }

    private function fail(
        ContentBinding $binding,
        string $message,
        OutputInterface $output
    ): void {
        $output->writeln(
            "<error>{$this->label($binding)}: {$message}</error>"
        );
    }

    private function label(ContentBinding $binding): string
    {
        return "Build-Plan, Eintrag {$this->number}, "
            . "Schema {$binding->schema}";
    }
}
