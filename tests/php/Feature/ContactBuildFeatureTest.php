<?php

declare(strict_types=1);

use App\Cli\CliContext;
use App\Cli\Command\BuildCommand;
use App\Cli\ConfigValues;
use App\Cli\Site\SiteValidateService;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Yaml\Yaml;

/**
 * build site prüft Formularschema und Kontakt-Meldungen, bevor
 * gerendert wird (ContactModuleValidator).
 */
final class ContactBuildFeatureTest extends FeatureTestCase
{
    private const FORM_FILE = '/build/contact-form.yaml';
    private const MESSAGES_FILE = '/contact/contact.yaml';

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['blog', 'home', 'lebenslauf'] as $dir) {
            $path = '/fixtures/' . $dir;
            $this->copyDir(
                $this->projectTemplateRoot() . $path,
                $this->templateRoot() . $path
            );
        }
    }

    public function testKarriereTemplateIsValid(): void
    {
        [$valid, $display] = $this->validate();

        self::assertTrue($valid, $display);
        self::assertStringContainsString('Kontakt: OK', $display);
    }

    public function testMissingSpanishTextFailsValidation(): void
    {
        $path = $this->templateRoot() . self::MESSAGES_FILE;
        $data = Yaml::parseFile($path);
        unset($data['messages']['invalid']['es']);
        file_put_contents($path, Yaml::dump($data, 6, 2));

        [$valid, $display] = $this->validate();

        self::assertFalse($valid);
        $flat = $this->flatten($display);
        self::assertStringContainsString('messages.invalid', $flat);
        self::assertStringContainsString('Sprache es', $flat);
        self::assertStringContainsString($path, $flat);
    }

    public function testInvalidFormSchemaStopsBuildEarly(): void
    {
        $path = $this->templateRoot() . self::FORM_FILE;
        $form = (string) file_get_contents($path);
        file_put_contents(
            $path,
            str_replace('type: text', 'type: phone', $form)
        );

        [$valid, $display] = $this->validate();
        self::assertFalse($valid);
        $flat = $this->flatten($display);
        self::assertStringContainsString($path, $flat);
        self::assertStringContainsString('/fields/0/type', $flat);
        self::assertStringContainsString('enum', $flat);

        $tester = new CommandTester(
            new BuildCommand(new CliContext($this->root))
        );
        $exitCode = $tester->execute([
            'pipeline' => 'dev',
            'task' => 'site',
        ]);
        self::assertNotSame(Command::SUCCESS, $exitCode);
        self::assertStringContainsString(
            'contact-form.yaml',
            $this->flatten($tester->getDisplay())
        );
        self::assertFileDoesNotExist(
            $this->root . '/var/cache/html/home/de/index.html'
        );
    }

    public function testWithoutSiteDefinitionContactIsNotChecked(): void
    {
        unlink($this->templateRoot() . '/build/site.yaml');
        unlink($this->templateRoot() . self::FORM_FILE);

        [$valid, $display] = $this->validate();

        self::assertTrue($valid, $display);
        self::assertStringNotContainsString('Kontakt:', $display);
    }

    /** @return array{bool, string} */
    private function validate(): array
    {
        $output = new BufferedOutput();
        $service = SiteValidateService::create(
            new ConfigValues([
                'CONTENT_LANGS' => 'de,es',
                'APP_BASE_PATH' => '/',
                'CONTENT_PATH' => self::TEMPLATE_PATH . '/fixtures',
                'TEMPLATE_PATH' => self::TEMPLATE_PATH,
                'SITE_NAME' => 'Alex B.',
            ]),
            $this->root,
            $this->root
        );
        $valid = $service->validate($output);
        return [$valid, $output->fetch()];
    }

    private function flatten(string $text): string
    {
        return (string) preg_replace('/\s+/', ' ', $text);
    }
}
