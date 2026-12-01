<?php

declare(strict_types=1);

use App\Cli\CliContext;
use App\Cli\Command\BuildCommand;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Yaml\Yaml;

/**
 * Die Kopfzeile zeigt den SITE_NAME, den der echte BuildCommand aus der
 * Pipeline-Datei auflöst, nicht name_kurz aus dem Inhalt. name_kurz
 * weicht im Test ab, weil die Demo-Werte sonst gleich wären.
 */
final class SiteHeaderPipelineFeatureTest extends FeatureTestCase
{
    private const NAME_KURZ = 'Inhalt-Kurzname 84448';
    private const HEADER = '/var/cache/html/site-header.de.html';

    protected function setUp(): void
    {
        parent::setUp();
        $this->copyDemoContent();
        $this->replaceNameKurz();
        unlink($this->root . self::HEADER);
    }

    public function testDevHeaderShowsSiteNameFromDevYaml(): void
    {
        $this->assertHeaderShowsPipelineSiteName('dev', []);
    }

    public function testPreviewHeaderShowsSiteNameFromPreview(): void
    {
        $this->assertHeaderShowsPipelineSiteName(
            'preview',
            $this->previewOverrides()
        );
    }

    /** @param array<string, string> $overrides */
    private function assertHeaderShowsPipelineSiteName(
        string $pipeline,
        array $overrides
    ): void {
        $siteName = $this->pipelineSiteName($pipeline);
        self::assertNotSame(self::NAME_KURZ, $siteName);

        $tester = new CommandTester(
            new BuildCommand(new CliContext($this->root))
        );
        $input = ['pipeline' => $pipeline, 'task' => 'site'];
        if ($overrides !== []) {
            $input['--overrides'] = json_encode($overrides);
        }
        $tester->execute($input);
        self::assertSame(
            0,
            $tester->getStatusCode(),
            $tester->getDisplay()
        );

        $header = (string) file_get_contents(
            $this->root . self::HEADER
        );
        self::assertStringContainsString(
            'class="site-name">'
                . htmlspecialchars($siteName, ENT_QUOTES | ENT_HTML5)
                . '<',
            $header
        );
        self::assertStringNotContainsString(self::NAME_KURZ, $header);
    }

    private function pipelineSiteName(string $pipeline): string
    {
        $file = $this->root . '/src/resources/pipeline-config/'
            . $pipeline . '.yaml';
        $data = Yaml::parseFile($file);
        self::assertIsArray($data);
        return (string) $data['site']['SITE_NAME'];
    }

    /**
     * Übrige Pflichtwerte von preview, ohne SITE_NAME.
     *
     * @return array<string, string>
     */
    private function previewOverrides(): array
    {
        return [
            'APP_ROOT_URL'        => 'https://example.invalid',
            'MAIL_TO_EMAIL'       => 'test@example.invalid',
            'SMTP_HOST'           => 'smtp.example.invalid',
            'SMTP_USER'           => 'testuser',
            'SMTP_PASS'           => 'testpass',
            'SMTP_FROM_EMAIL'     => 'from@example.invalid',
            'SFTP_SERVER_DIR'     => '/deploy/preview',
            'SFTP_HOST'           => 'sftp.example.invalid',
            'SFTP_USER'           => 'sftpuser',
            'SFTP_PASS'           => 'sftppass',
            'SSH_KNOWN_HOST_LINE' =>
                'sftp.example.invalid ssh-rsa AAAA',
        ];
    }

    private function copyDemoContent(): void
    {
        foreach (['blog', 'home', 'lebenslauf'] as $dir) {
            $this->copyDir(
                $this->projectTemplateRoot() . '/fixtures/' . $dir,
                $this->templateRoot() . '/fixtures/' . $dir
            );
        }
        $this->copyDir(
            $this->projectTemplateRoot() . '/contact',
            $this->templateRoot() . '/contact'
        );
    }

    private function replaceNameKurz(): void
    {
        $file = $this->templateRoot() . '/fixtures/site/site.yaml';
        $data = Yaml::parseFile($file);
        self::assertIsArray($data);
        self::assertArrayHasKey('name_kurz', $data);
        $data['name_kurz'] = self::NAME_KURZ;
        file_put_contents($file, Yaml::dump($data, 4));
    }
}
