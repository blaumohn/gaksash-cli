<?php

namespace App\Cli\Site;

use App\Cli\ConfigValues;
use App\Http\Contact\ContactForm;
use App\Http\Contact\ContactMessages;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Prüft beim Build Formularschema und Meldungen des Kontakt-Moduls,
 * damit ein Fehler nicht erst beim Start oder ersten POST auffällt.
 */
final class ContactModuleValidator implements ContentValidatorInterface
{
    /**
     * @param string $packageRoot Paketwurzel (Schemas des Gerüsts)
     * @param string $templateRoot aufgelöste Vorlagenwurzel
     */
    public function __construct(
        private readonly ConfigValues $config,
        private readonly string $packageRoot,
        private readonly string $templateRoot
    ) {
    }

    public function validateContent(OutputInterface $output): bool
    {
        try {
            $form = ContactForm::load(
                $this->templateRoot,
                $this->packageRoot
            );
            ContactMessages::load(
                $this->templateRoot,
                $this->packageRoot,
                $form,
                $this->languages()
            );
        } catch (\RuntimeException $e) {
            $output->writeln(
                "<error>Kontakt: {$e->getMessage()}</error>"
            );
            return false;
        }
        $output->writeln('Kontakt: OK');
        return true;
    }

    /** Die Schemas liegen im Gerüst, nicht unter build/schemas. */
    public function schemaNames(): array
    {
        return [];
    }

    /** @return list<string> */
    private function languages(): array
    {
        $raw = strtolower((string) $this->config->get('CONTENT_LANGS'));
        $parts = array_map('trim', explode(',', $raw));
        return array_values(array_unique(array_filter($parts)));
    }
}
