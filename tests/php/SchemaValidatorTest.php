<?php

declare(strict_types=1);

use App\Http\SchemaValidator;
use PHPUnit\Framework\TestCase;

final class SchemaValidatorTest extends TestCase
{
    public function testMissingSchemaFileNamesFullPath(): void
    {
        $path = sys_get_temp_dir() . '/schema-gibt-es-nicht-'
            . bin2hex(random_bytes(6)) . '/site.schema.json';

        $errors = (new SchemaValidator($path))->validate([]);

        $this->assertSame(
            ['Schema konnte nicht geladen werden: ' . $path],
            $errors
        );
    }

    public function testInvalidSchemaFileNamesFullPath(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'schema-');
        file_put_contents($path, '{kein json');
        try {
            $errors = (new SchemaValidator($path))->validate([]);
        } finally {
            unlink($path);
        }

        $this->assertSame(['Schema ist ungültig: ' . $path], $errors);
    }
}
