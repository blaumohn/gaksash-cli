<?php

declare(strict_types=1);

namespace App\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * scripts/grenze-pruefen.php (lint:grenze) mit Probedateien: Die
 * Wurzel ist ein Testordner mit einer Laufzeit-Attrappe (eine
 * öffentliche, eine interne und eine Bauwerkzeug-Klasse).
 */
final class GrenzePruefenTest extends TestCase
{
    private const SOURCE = '/vendor/blaumohn/gaksash-runtime/src/Http';
    private const USE = "<?php\n\nuse Gaksash\\Runtime\\";
    private const MARKED = 'tests/vorlage/tests/Feature/MarkedTest.php';
    private const MARK = '// grenze-pruefen: erlaubt AppContext, '
        . "ErrorHandler (app-844.5.58)\n";

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/grenze-'
            . bin2hex(random_bytes(6));
        $this->classFile('Oeffentlich', '');
        $this->classFile('Intern', "/**\n * @internal\n */\n");
        $this->classFile(
            'Werkzeug',
            "/**\n * @internal Nur für die CLI (Bauwerkzeug)\n */\n"
        );
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->root);
    }

    public function testEmptyProjectIsGreen(): void
    {
        $result = $this->check();

        self::assertSame(0, $result->getExitCode());
        self::assertStringContainsString('ok', $result->getOutput());
    }

    public function testTemplateMayNamePublicClass(): void
    {
        $this->probe('tests/vorlage/php/X.php', 'Oeffentlich');

        self::assertSame(0, $this->check()->getExitCode());
    }

    public function testTemplateNamesInternalClass(): void
    {
        $this->probe('tests/vorlage/php/X.php', 'Intern', 3);

        $this->assertViolation(
            'tests/vorlage/php/X.php:3: Gaksash\\Runtime\\Intern: '
            . 'interne Klasse'
        );
    }

    public function testTemplateNamesBuildTool(): void
    {
        $this->probe('tests/vorlage/php/X.php', 'Werkzeug');

        $this->assertViolation(
            'tests/vorlage/php/X.php:3: Gaksash\\Runtime\\Werkzeug: '
            . 'Bauwerkzeug der CLI'
        );
    }

    public function testTemplateTestsMayNameBuildTool(): void
    {
        $this->probe('tests/vorlage/tests/XTest.php', 'Werkzeug');

        self::assertSame(0, $this->check()->getExitCode());
    }

    public function testTemplateTestsMayNotNameInternalClass(): void
    {
        $this->probe('tests/vorlage/tests/XTest.php', 'Intern');

        $this->assertViolation('tests/vorlage/tests/XTest.php:3:');
    }

    public function testCliMayNameBuildTool(): void
    {
        $this->probe('src/cli/php/X.php', 'Werkzeug');

        self::assertSame(0, $this->check()->getExitCode());
    }

    public function testCliNamesInternalClass(): void
    {
        $this->probe('src/cli/php/X.php', 'Intern');

        $this->assertViolation(
            'src/cli/php/X.php:3: Gaksash\\Runtime\\Intern: '
            . 'interne Klasse'
        );
    }

    public function testUnknownClassIsViolation(): void
    {
        $this->probe('src/cli/php/X.php', 'Fehlt');

        $this->assertViolation(
            'src/cli/php/X.php:3: Gaksash\\Runtime\\Fehlt: '
            . 'unbekannte Klasse'
        );
    }

    public function testFullyQualifiedNameIsFound(): void
    {
        $this->write(
            'tests/vorlage/php/X.php',
            "<?php\n\n\$x = \\Gaksash\\Runtime\\Intern::class;\n"
        );

        $this->assertViolation('tests/vorlage/php/X.php:3:');
    }

    public function testGroupUseIsChecked(): void
    {
        $this->write(
            'tests/vorlage/php/X.php',
            "<?php\n\nuse Gaksash\\Runtime\\{Oeffentlich, Intern};\n"
        );

        $this->assertViolation('Gaksash\\Runtime\\Intern');
    }

    public function testGroupUseWithAliasIsChecked(): void
    {
        $this->write(
            'tests/vorlage/php/X.php',
            "<?php\n\nuse Gaksash\\Runtime\\"
            . "{Oeffentlich as O, Intern as I};\n"
        );

        $result = $this->check();

        self::assertSame(1, $result->getExitCode());
        self::assertStringContainsString(
            'Gaksash\\Runtime\\Intern: interne Klasse',
            $result->getErrorOutput()
        );
        self::assertStringNotContainsString(
            'OeffentlichasO',
            $result->getErrorOutput()
        );
        self::assertStringNotContainsString(
            'Oeffentlich:',
            $result->getErrorOutput()
        );
    }

    public function testGroupUseWithAliasOfPublicClassIsGreen(): void
    {
        $this->write(
            'tests/vorlage/php/X.php',
            "<?php\n\nuse Gaksash\\Runtime\\{Oeffentlich as O};\n"
        );

        self::assertSame(0, $this->check()->getExitCode());
    }

    public function testNamespaceImportResolvesRelativeName(): void
    {
        $this->write(
            'tests/vorlage/php/X.php',
            "<?php\n\nuse Gaksash\\Runtime;\n\n"
            . "\$x = new Runtime\\Intern();\n"
        );

        $this->assertViolation(
            'tests/vorlage/php/X.php:5: Gaksash\\Runtime\\Intern: '
            . 'interne Klasse'
        );
    }

    public function testNamespaceImportWithAliasAndSubnamespace(): void
    {
        $this->classFile('Teil/Zwei', "/**\n * @internal\n */\n");
        $this->write(
            'tests/vorlage/php/X.php',
            "<?php\n\nuse Gaksash\\Runtime\\Teil as T;\n\n"
            . "\$x = new T\\Zwei();\n"
        );

        $this->assertViolation(
            'tests/vorlage/php/X.php:5: Gaksash\\Runtime\\Teil\\Zwei: '
            . 'interne Klasse'
        );
    }

    public function testNamespaceImportWithPublicClassIsGreen(): void
    {
        $this->write(
            'tests/vorlage/php/X.php',
            "<?php\n\nuse Gaksash\\Runtime;\n\n"
            . "\$x = new Runtime\\Oeffentlich();\n"
        );

        self::assertSame(0, $this->check()->getExitCode());
    }

    public function testInvalidRootAborts(): void
    {
        $process = new Process([
            PHP_BINARY,
            dirname(__DIR__, 2) . '/scripts/grenze-pruefen.php',
            '--wurzel=' . $this->root . '/gibt-es-nicht',
        ]);
        $process->run();

        self::assertSame(2, $process->getExitCode());
        self::assertStringContainsString(
            'ungültig',
            $process->getErrorOutput()
        );
    }

    public function testUnknownArgumentAborts(): void
    {
        $process = new Process([
            PHP_BINARY,
            dirname(__DIR__, 2) . '/scripts/grenze-pruefen.php',
            '--root=' . $this->root,
        ]);
        $process->run();

        self::assertSame(2, $process->getExitCode());
    }

    public function testUnknownClassIsReportedInMarkedFile(): void
    {
        $this->markedProbe('AppContext');

        $this->assertViolation(
            self::MARKED . ':4: Gaksash\\Runtime\\AppContext: '
            . 'unbekannte Klasse'
        );
    }

    public function testNamespaceImportAfterCommaIsResolved(): void
    {
        $this->write(
            'tests/vorlage/php/X.php',
            "<?php\n\nuse Psr\\Log\\LoggerInterface,\n"
            . "    Gaksash\\Runtime;\n\n"
            . "\$x = new Runtime\\Intern();\n"
        );

        $this->assertViolation(
            'tests/vorlage/php/X.php:6: Gaksash\\Runtime\\Intern: '
            . 'interne Klasse'
        );
    }

    public function testNamespaceImportAfterCommaWithAlias(): void
    {
        $this->write(
            'tests/vorlage/php/X.php',
            "<?php\n\nuse Psr\\Log\\LoggerInterface as L,\n"
            . "    Gaksash\\Runtime as R;\n\n"
            . "\$x = new R\\Intern();\n"
        );

        $this->assertViolation(
            'tests/vorlage/php/X.php:6: Gaksash\\Runtime\\Intern: '
            . 'interne Klasse'
        );
    }

    public function testCliTestsAreFree(): void
    {
        $this->probe('tests/php/X.php', 'Intern');
        $this->probe('tests/consumer/X.php', 'Fehlt');

        $result = $this->check();

        self::assertSame(1, $result->getExitCode());
        self::assertStringNotContainsString(
            'tests/php',
            $result->getErrorOutput()
        );
        self::assertStringContainsString(
            'tests/consumer/X.php:3: Gaksash\\Runtime\\Fehlt',
            $result->getErrorOutput()
        );
    }

    public function testMarkAllowsInternalClass(): void
    {
        $this->markedProbe('AppContext');
        $this->classFile('AppContext', "/**\n * @internal\n */\n");

        self::assertSame(0, $this->check()->getExitCode());
    }

    public function testMarkDoesNotCoverOtherClasses(): void
    {
        $this->markedProbe('Intern');

        $this->assertViolation(self::MARKED . ':4:');
    }

    public function testMarkInTemplateCodeIsIgnored(): void
    {
        $this->write(
            'tests/vorlage/php/X.php',
            "<?php\n" . self::MARK . "use Gaksash\\Runtime\\Intern;\n"
        );

        $this->assertViolation('tests/vorlage/php/X.php:3:');
    }

    public function testMarkInStringIsIgnored(): void
    {
        $this->write(
            self::MARKED,
            "<?php\n\$m = '// grenze-pruefen: erlaubt Intern (x)';\n"
            . "use Gaksash\\Runtime\\Intern;\n"
        );

        $this->assertViolation(self::MARKED . ':3:');
    }

    public function testMentionsInCommentsAndStringsAreIgnored(): void
    {
        $this->write(
            'tests/vorlage/php/X.php',
            "<?php\n// Gaksash\\Runtime\\Intern\n"
            . "\$s = 'Gaksash\\Runtime\\Intern';\n"
        );

        self::assertSame(0, $this->check()->getExitCode());
    }

    private function markedProbe(string $class): void
    {
        $this->write(
            self::MARKED,
            "<?php\n" . self::MARK . "\nuse Gaksash\\Runtime\\$class;\n"
        );
    }

    private function classFile(string $name, string $docblock): void
    {
        $parts = explode('/', $name);
        $class = array_pop($parts);
        $namespace = implode('\\', ['Gaksash\\Runtime', ...$parts]);
        $this->write(
            self::SOURCE . '/' . $name . '.php',
            "<?php\n\nnamespace $namespace;\n\n"
            . $docblock . "final class $class\n{\n}\n"
        );
    }

    private function probe(
        string $file,
        string $class,
        int $line = 3
    ): void {
        $padding = str_repeat("\n", $line - 3);
        $this->write(
            $file,
            self::USE . $class . ";\n" . $padding
        );
    }

    private function write(string $file, string $content): void
    {
        $path = $this->root . '/' . ltrim($file, '/');
        (new Filesystem())->mkdir(dirname($path));
        file_put_contents($path, $content);
    }

    private function check(): Process
    {
        $process = new Process([
            PHP_BINARY,
            dirname(__DIR__, 2) . '/scripts/grenze-pruefen.php',
            '--wurzel=' . $this->root,
        ]);
        $process->run();
        return $process;
    }

    private function assertViolation(string $expected): void
    {
        $result = $this->check();

        self::assertSame(1, $result->getExitCode());
        self::assertStringContainsString(
            $expected,
            $result->getErrorOutput()
        );
    }
}
