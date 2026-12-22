<?php

namespace App\Cli\Site;

use App\Cli\ConfigValues;
use Gaksash\Runtime\Contact\ContactForm;
use Gaksash\Runtime\Contact\ContactMessages;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Prüft beim Build Formularschema und Meldungen des Kontakt-Moduls,
 * damit ein Fehler nicht erst beim Start oder ersten POST auffällt.
 */
final class ContactModuleValidator implements ContentValidatorInterface
{
    /**
     * @param string $runtimeRoot Paketwurzel der Laufzeit (Schemas)
     * @param string $templateRoot aufgelöste Vorlagenwurzel
     */
    public function __construct(
        private readonly ConfigValues $config,
        private readonly string $runtimeRoot,
        private readonly string $templateRoot
    ) {
    }

    public function validateContent(OutputInterface $output): bool
    {
        try {
            $form = ContactForm::load(
                $this->templateRoot,
                $this->runtimeRoot
            );
            ContactMessages::load(
                $this->templateRoot,
                $this->runtimeRoot,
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

    /** Schemas liegen im Laufzeit-Paket, nicht unter build/schemas. */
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
