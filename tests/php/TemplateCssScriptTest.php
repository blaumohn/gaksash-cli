<?php

declare(strict_types=1);

use App\Cli\Util\TemplateCssScript;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * TemplateCssScript nimmt nur die Aufgaben build und lint an; das
 * Prozessverhalten belegen die Python-Tests am echten Skript.
 */
final class TemplateCssScriptTest extends TestCase
{
    public function testRunRejectsOtherTaskBeforeStartingProcess(): void
    {
        $script = new TemplateCssScript(
            sys_get_temp_dir() . '/template-css-gibt-es-nicht'
        );
        $output = new BufferedOutput();

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('bauen');
        try {
            $script->run('bauen', '/irgendwo', $output);
        } finally {
            self::assertSame('', $output->fetch());
        }
    }
}
