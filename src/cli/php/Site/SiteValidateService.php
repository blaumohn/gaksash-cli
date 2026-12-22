<?php

namespace App\Cli\Site;

use App\Cli\ConfigValues;
use App\Cli\RuntimePackage;
use Gaksash\Runtime\SiteDefinition;
use Gaksash\Runtime\TemplateRoot;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Filesystem\Path;

final class SiteValidateService
{
    private const SHARED_DEFINITION_SCHEMAS = ['common.schema.json'];

    /** @param ContentValidatorInterface[] $validators */
    public function __construct(
        private readonly array $validators,
        private readonly string $templateRoot
    ) {
    }

    /**
     * Schemas der Site und des Kontakt-Moduls kommen aus dem
     * Laufzeit-Paket (RuntimePackage).
     *
     * @param string $packageRoot Paketwurzel (Build-Plan-Schema)
     * @param string $projectRoot Projektwurzel (TEMPLATE_PATH, Inhalte)
     */
    public static function create(
        ConfigValues $config,
        string $packageRoot,
        string $projectRoot
    ): self {
        $templateRoot = TemplateRoot::resolve(
            $projectRoot,
            $config->get(TemplateRoot::KEY)
        );
        $validators = BuildPlan::load(
            $packageRoot,
            $projectRoot,
            $templateRoot
        )->renderers($config);
        if (self::hasLabels($templateRoot)) {
            $validators[] = new LabelsValidator(
                $config,
                $projectRoot,
                $templateRoot
            );
        }
        $runtimeRoot = RuntimePackage::root();
        if (self::hasContactModule($templateRoot, $runtimeRoot)) {
            $validators[] = new ContactModuleValidator(
                $config,
                $runtimeRoot,
                $templateRoot
            );
        }
        return new self($validators, $templateRoot);
    }

    /**
     * Ohne build/site.yaml entfällt die Prüfung; die fehlende
     * Site-Definition meldet die Runtime selbst.
     */
    private static function hasContactModule(
        string $templateRoot,
        string $runtimeRoot
    ): bool {
        $sitePath = Path::join($templateRoot, 'build', 'site.yaml');
        if (!is_file($sitePath)) {
            return false;
        }
        return SiteDefinition::load($templateRoot, $runtimeRoot)
            ->modulePath('contact') !== null;
    }

    public function validate(OutputInterface $output): bool
    {
        $allValid = $this->validateSchemaCoverage($output);
        foreach ($this->validators as $validator) {
            if (!$validator->validateContent($output)) {
                $allValid = false;
            }
        }
        return $allValid;
    }

    private function validateSchemaCoverage(OutputInterface $output): bool
    {
        $declared = [];
        foreach ($this->validators as $validator) {
            foreach ($validator->schemaNames() as $name) {
                $declared[$name] = true;
            }
        }

        $schemaDir = Path::join($this->templateRoot, 'build', 'schemas');
        $allValid = true;
        foreach (glob(Path::join($schemaDir, '*.json')) ?: [] as $schemaPath) {
            $name = basename($schemaPath);
            if (in_array($name, self::SHARED_DEFINITION_SCHEMAS, true)) {
                continue;
            }
            if (!isset($declared[$name])) {
                $output->writeln("<error>Schema ohne Validator-Bindung: {$name}</error>");
                $allValid = false;
            }
        }
        return $allValid;
    }

    private static function hasLabels(string $templateRoot): bool
    {
        return is_file(LabelsValidator::labelsPath($templateRoot))
            || is_file(Path::join(
                $templateRoot,
                'build',
                'schemas',
                LabelsValidator::SCHEMA
            ));
    }
}
