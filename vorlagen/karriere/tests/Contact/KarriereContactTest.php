<?php

declare(strict_types=1);

use Gaksash\Runtime\Contact\ContactForm;
use Gaksash\Runtime\Contact\ContactMessages;
use App\Cli\RuntimePackage;
use PHPUnit\Framework\TestCase;

/** Formularschema, Meldungen und Mail-Texte der Karriere-Vorlage. */
final class KarriereContactTest extends TestCase
{
    private const LANGS = ['de', 'en', 'es', 'pt'];

    public function testKarriereTemplateDeclaresThreeFields(): void
    {
        $form = ContactForm::load(
            VORLAGE_ROOT,
            RuntimePackage::root()
        );

        self::assertSame(
            [
                [
                    'name' => 'name',
                    'type' => 'text',
                    'required' => true,
                ],
                [
                    'name' => 'email',
                    'type' => 'email',
                    'required' => true,
                ],
                [
                    'name' => 'message',
                    'type' => 'textarea',
                    'required' => true,
                ],
            ],
            $form->fields()
        );
        self::assertSame(
            ['name' => '', 'email' => '', 'message' => ''],
            $form->emptyValues()
        );
    }

    public function testKarriereTemplateLoadsAllSiteLanguages(): void
    {
        $messages = $this->karriere();

        self::assertSame(
            'Bitte alle Felder korrekt ausfüllen.',
            $messages->text('invalid', 'de')
        );
        self::assertSame('Contacto', $messages->text('title', 'es'));
        foreach (self::LANGS as $lang) {
            self::assertNotSame(
                '',
                $messages->text('rate_limited_title', $lang)
            );
        }
    }

    public function testMailMatchesPreviousMailByteForByte(): void
    {
        $mail = $this->karriere()->mailMessage([
            'name' => 'Max Mustermann',
            'email' => 'max@example.com',
            'message' => "Zeile eins\nZeile zwei",
        ]);

        self::assertSame('Contact', $mail->module);
        self::assertSame(
            'Neue Nachricht von Max Mustermann',
            $mail->title
        );
        self::assertSame(
            "Name: Max Mustermann\nE-Mail: max@example.com\n\n"
                . "Nachricht:\nZeile eins\nZeile zwei",
            $mail->body
        );
    }

    private function karriere(): ContactMessages
    {
        return ContactMessages::load(
            VORLAGE_ROOT,
            RuntimePackage::root(),
            ContactForm::load(VORLAGE_ROOT, RuntimePackage::root()),
            self::LANGS
        );
    }
}
