<?php

declare(strict_types=1);

use App\Http\Contact\ContactForm;
use PHPUnit\Framework\TestCase;

/** Formularschema der Vorlage: Laden, Auslesen und Prüfen. */
final class ContactFormTest extends TestCase
{
    private string $tmp = '';

    protected function tearDown(): void
    {
        if ($this->tmp !== '') {
            self::removeTree($this->tmp);
        }
    }

    public function testKarriereTemplateDeclaresThreeFields(): void
    {
        $form = ContactForm::load(
            self::projectRoot() . '/vorlagen/karriere',
            self::projectRoot()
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

    public function testExtractKeepsSchemaFieldsTrimmed(): void
    {
        $form = $this->karriere();

        $values = $form->extract([
            'name' => '  Max  ',
            'message' => "\nHallo\n",
            'foo' => 'bar',
            'captcha_id' => 'x',
            'captcha_answer' => 'y',
        ]);

        self::assertSame(
            ['name' => 'Max', 'email' => '', 'message' => 'Hallo'],
            $values
        );
    }

    public function testRequiredFieldEmptyAfterTrimIsInvalid(): void
    {
        $form = $this->karriere();
        $values = $form->extract([
            'name' => '   ',
            'email' => 'max@example.com',
            'message' => 'Hallo',
        ]);

        self::assertFalse($form->isValid($values));
        $values['name'] = 'Max';
        self::assertTrue($form->isValid($values));
    }

    public function testInvalidEmailIsInvalid(): void
    {
        $form = $this->karriere();

        self::assertFalse($form->isValid([
            'name' => 'Max',
            'email' => 'keine-adresse',
            'message' => 'Hallo',
        ]));
    }

    public function testEmptyOptionalEmailIsValid(): void
    {
        $form = $this->formFrom(<<<YAML
        fields:
          - name: name
            type: text
            required: true
          - name: reply_to
            type: email
        YAML);

        self::assertTrue(
            $form->isValid(['name' => 'Max', 'reply_to' => ''])
        );
        self::assertFalse(
            $form->isValid(['name' => 'Max', 'reply_to' => 'x@'])
        );
        self::assertFalse($form->fields()[1]['required']);
    }

    public function testMissingFileNamesPath(): void
    {
        $root = $this->tempRoot();
        $path = $root . '/build/contact-form.yaml';

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("Formularschema fehlt: {$path}");

        ContactForm::load($root, self::projectRoot());
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function invalidSchemas(): iterable
    {
        yield 'YAML-Fehler' => [
            "fields: [\n  - name: x",
            ['YAML-Fehler'],
        ];
        yield 'unbekannte Art' => [
            "fields:\n  - name: phone\n    type: phone\n",
            ['ungültig', 'type'],
        ];
        yield 'unbekannter Schlüssel' => [
            "fields:\n  - name: name\n    type: text\n    label: N\n",
            ['ungültig', 'label'],
        ];
        yield 'CAPTCHA-Feld' => [
            "fields:\n  - name: captcha_id\n    type: text\n",
            ['captcha_id', 'CAPTCHA-Feld des Gerüsts'],
        ];
        yield 'doppeltes Feld' => [
            "fields:\n  - name: name\n    type: text\n"
                . "  - name: name\n    type: email\n",
            ['Feld name', 'doppeltes Feld'],
        ];
    }

    /**
     * @param list<string> $parts
     * @dataProvider invalidSchemas
     */
    public function testInvalidSchemaNamesReasonAndPath(
        string $yaml,
        array $parts
    ): void {
        $root = $this->tempRoot();
        $path = $root . '/build/contact-form.yaml';
        file_put_contents($path, $yaml);

        try {
            ContactForm::load($root, self::projectRoot());
            self::fail('RuntimeException erwartet');
        } catch (RuntimeException $e) {
            $message = $e->getMessage();
        }

        self::assertStringContainsString($path, $message);
        foreach ($parts as $part) {
            self::assertStringContainsString($part, $message);
        }
    }

    private function karriere(): ContactForm
    {
        return ContactForm::load(
            self::projectRoot() . '/vorlagen/karriere',
            self::projectRoot()
        );
    }

    private function formFrom(string $yaml): ContactForm
    {
        $root = $this->tempRoot();
        file_put_contents($root . '/build/contact-form.yaml', $yaml);
        return ContactForm::load($root, self::projectRoot());
    }

    private function tempRoot(): string
    {
        $this->tmp = sys_get_temp_dir()
            . '/contact-form-' . bin2hex(random_bytes(6));
        mkdir($this->tmp . '/build', 0775, true);
        return $this->tmp;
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
