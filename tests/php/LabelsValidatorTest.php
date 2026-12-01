<?php

declare(strict_types=1);

use App\Cli\ConfigValues;
use App\Cli\Site\LabelsValidator;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Filesystem\Filesystem;

final class LabelsValidatorTest extends TestCase
{
    private const BUILD_DIR = '/vorlagen/karriere/build';

    public function testRepositoryLabelsAreValid(): void
    {
        $validator = new LabelsValidator(
            new ConfigValues([]),
            dirname(__DIR__, 2),
            dirname(__DIR__, 2) . '/vorlagen/karriere'
        );
        $output = new BufferedOutput();

        self::assertTrue($validator->validateContent($output));
        $message = $output->fetch();
        self::assertStringContainsString('Labels: OK', $message);
    }

    public function testLabelsWithoutBlogAreInvalid(): void
    {
        $source = dirname(__DIR__, 2) . self::BUILD_DIR;
        $suffix = '/labels-' . bin2hex(random_bytes(8));
        $root = sys_get_temp_dir() . $suffix;
        $buildDir = $root . self::BUILD_DIR;
        $fs = new Filesystem();

        try {
            $labels = file_get_contents($source . '/labels.json');
            $data = json_decode(
                (string) $labels,
                true,
                512,
                JSON_THROW_ON_ERROR
            );
            unset($data['blog']);
            $fs->dumpFile(
                $buildDir . '/labels.json',
                json_encode($data, JSON_THROW_ON_ERROR)
            );
            $fs->mirror($source . '/schemas', $buildDir . '/schemas');

            $config = new ConfigValues([]);
            $validator = new LabelsValidator(
                $config,
                $root,
                $root . '/vorlagen/karriere'
            );
            $output = new BufferedOutput();
            self::assertFalse($validator->validateContent($output));
            $message = $output->fetch();
            self::assertStringContainsString(
                'Labels: ungültig.',
                $message
            );
        } finally {
            $fs->remove($root);
        }
    }
}
