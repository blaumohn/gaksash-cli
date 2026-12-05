<?php

declare(strict_types=1);

use App\Http\Contact\ContactForm;
use App\Http\Contact\ContactMessages;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/** Meldungen je Sprache und Mail-Texte der Vorlage. */
final class ContactMessagesTest extends TestCase
{
    private const LANGS = ['de', 'en', 'es', 'pt'];

    private string $tmp = '';

    protected function tearDown(): void
    {
        if ($this->tmp !== '') {
            self::removeTree($this->tmp);
        }
    }

    public function testMailFollowsSchemaOrderAndTypes(): void
    {
        $root = $this->tempRoot();
        $this->writeForm($root, [
            ['name' => 'note', 'type' => 'textarea'],
            ['name' => 'phone', 'type' => 'text'],
        ]);
        $data = $this->testvorlageData();
        $data['mail'] = [
            'subject' => 'Rückruf {phone}',
            'labels' => ['note' => 'Notiz', 'phone' => 'Telefon'],
        ];
        $this->writeMessages($root, $data);
        $form = ContactForm::load($root, self::projectRoot());

        $mail = ContactMessages::load(
            $root,
            self::projectRoot(),
            $form,
            self::LANGS
        )->mailMessage(['note' => 'Bitte', 'phone' => '123']);

        self::assertSame('Rückruf 123', $mail->title);
        self::assertSame("Notiz:\nBitte\nTelefon: 123", $mail->body);
    }

    public function testMissingLanguageNamesKeyLanguageAndFile(): void
    {
        $data = $this->testvorlageData();
        unset($data['messages']['invalid']['es']);

        $message = $this->loadError($data);

        self::assertStringContainsString('messages.invalid', $message);
        self::assertStringContainsString('Sprache es', $message);
        self::assertStringContainsString('contact.yaml', $message);
    }

    public function testMissingMailLabelNamesFieldAndFile(): void
    {
        $data = $this->testvorlageData();
        unset($data['mail']['labels']['email']);

        $message = $this->loadError($data);

        self::assertStringContainsString('Feld email', $message);
        self::assertStringContainsString('contact.yaml', $message);
    }

    public function testUnknownPlaceholderNamesItAndFile(): void
    {
        $data = $this->testvorlageData();
        $data['mail']['subject'] = 'Neue Nachricht von {vorname}';

        $message = $this->loadError($data);

        self::assertStringContainsString('{vorname}', $message);
        self::assertStringContainsString('contact.yaml', $message);
    }

    public function testMissingFileNamesPath(): void
    {
        $root = $this->tempRoot();
        $path = $root . '/contact/contact.yaml';

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(
            "Kontakt-Meldungen fehlen: {$path}"
        );

        ContactMessages::load(
            $root,
            self::projectRoot(),
            $this->testvorlageForm(),
            self::LANGS
        );
    }

    private function testvorlageForm(): ContactForm
    {
        return ContactForm::load(
            self::testvorlageRoot(),
            self::projectRoot()
        );
    }

    /** @return array<string, mixed> */
    private function testvorlageData(): array
    {
        return Yaml::parseFile(
            self::testvorlageRoot() . '/contact/contact.yaml'
        );
    }

    /** @param array<string, mixed> $data */
    private function loadError(array $data): string
    {
        $root = $this->tempRoot();
        $this->writeMessages($root, $data);
        try {
            ContactMessages::load(
                $root,
                self::projectRoot(),
                $this->testvorlageForm(),
                self::LANGS
            );
        } catch (RuntimeException $e) {
            self::assertStringContainsString(
                $root . '/contact/contact.yaml',
                $e->getMessage()
            );
            return $e->getMessage();
        }
        self::fail('RuntimeException erwartet');
    }

    /** @param list<array<string, string>> $fields */
    private function writeForm(string $root, array $fields): void
    {
        mkdir($root . '/build', 0775, true);
        file_put_contents(
            $root . '/build/contact-form.yaml',
            Yaml::dump(['fields' => $fields], 4, 2)
        );
    }

    /** @param array<string, mixed> $data */
    private function writeMessages(string $root, array $data): void
    {
        mkdir($root . '/contact', 0775, true);
        file_put_contents(
            $root . '/contact/contact.yaml',
            Yaml::dump($data, 6, 2)
        );
    }

    private function tempRoot(): string
    {
        $this->tmp = sys_get_temp_dir()
            . '/contact-messages-' . bin2hex(random_bytes(6));
        mkdir($this->tmp, 0775, true);
        return $this->tmp;
    }

    private static function testvorlageRoot(): string
    {
        return self::projectRoot() . '/tests/vorlage';
    }

    private static function projectRoot(): string
    {
        return dirname(__DIR__, 3);
    }

    private static function removeTree(string $dir): void
    {
        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator(
                $dir,
                FilesystemIterator::SKIP_DOTS
            ),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir()
                ? rmdir($item->getPathname())
                : unlink($item->getPathname());
        }
        rmdir($dir);
    }
}
