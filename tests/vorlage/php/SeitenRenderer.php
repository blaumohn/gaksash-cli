<?php

namespace Testvorlage;

use App\Cli\Site\BaseContentRenderer;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\Yaml\Yaml;

/**
 * Einziger Renderer der Testvorlage: Kopf und Fuß, Sprachauswahl,
 * Fehlerfragmente, Startseite, Token-Seite (öffentlich und privat für
 * das Profil demo) und die Kontaktvorlage je Sprache. Fehlt eine
 * Inhaltsdatei, bricht der Build mit ihrem Pfad ab.
 */
final class SeitenRenderer extends BaseContentRenderer
{
    public const SCHEMA = 'texte.schema.json';

    /** Inhaltsdatei => Artefakt mit {lang}. */
    private const SEITEN = [
        'start.yaml' => 'start/{lang}/index.html',
        'privat-demo.yaml' => 'privat-demo.{lang}.html',
    ];

    /** Texte der Vorlage je Sprache. */
    private const TEXTE = [
        'de' => [
            'auswahl' => 'Sprache wählen',
            'kontakt' => 'Kontakt',
            'label-name' => 'Name',
            'label-email' => 'E-Mail',
            'label-message' => 'Nachricht',
            'label-captcha' => 'Ergebnis der Aufgabe im Bild',
            'privat' => 'Nur mit Token.',
            'not-found' => 'Nicht gefunden',
            'token-invalid' => 'Token ungültig',
        ],
        'en' => [
            'auswahl' => 'Choose language',
            'kontakt' => 'Contact',
            'label-name' => 'Name',
            'label-email' => 'Email',
            'label-message' => 'Message',
            'label-captcha' => 'Answer to the task in the image',
            'privat' => 'Token required.',
            'not-found' => 'Not found',
            'token-invalid' => 'Invalid token',
        ],
    ];

    public function sectionKey(): ?string
    {
        return 'seiten';
    }

    public function schemaNames(): array
    {
        return [self::SCHEMA];
    }

    public function validateContent(OutputInterface $output): bool
    {
        $valid = true;
        foreach (array_keys(self::SEITEN) as $file) {
            $path = $this->contentPath($file);
            if (!is_file($path)) {
                $output->writeln(
                    "<error>Inhaltsdatei fehlt: {$path}</error>"
                );
                $valid = false;
                continue;
            }
            $valid = $this->validateYamlFile(
                $path,
                self::SCHEMA,
                $file,
                $output
            ) && $valid;
        }
        return $valid;
    }

    public function render(OutputInterface $output): void
    {
        $twig = $this->buildTwig();
        $cache = $this->buildStorage();
        $langs = $this->resolveLangs();
        $site = $this->config->get('SITE_NAME');
        $titles = [];
        foreach ($langs as $lang) {
            $text = $this->texte($lang);
            $titles[] = $text['auswahl'];
            foreach (['kopf', 'fuss'] as $teil) {
                $html = $twig->render('rahmen.html.twig', [
                    'teil' => $teil,
                    'lang' => $lang,
                    'site_name' => $site,
                    'kontakt' => $text['kontakt'],
                ]);
                $teil === 'kopf'
                    ? $cache->saveHeaderFragmentForLang($lang, $html)
                    : $cache->saveFooterFragmentForLang($lang, $html);
            }
        }
        $cache->saveLangSelectTitle(implode(' / ', $titles));
        $cache->saveLangSelectMessage(
            '<p>' . htmlspecialchars(implode(' / ', $titles)) . '</p>'
        );
        foreach ($langs as $lang) {
            $this->renderLang($lang, $output);
        }
    }

    private function renderLang(
        string $lang,
        OutputInterface $output
    ): void {
        $twig = $this->buildTwig();
        $cache = $this->buildStorage();
        $text = $this->texte($lang);
        $base = [
            'lang' => $lang,
            'site_header' => $cache->getHeaderFragmentForLang($lang),
            'site_footer' => $cache->getFooterFragmentForLang($lang),
        ];
        foreach (self::SEITEN as $file => $artifact) {
            $data = $this->pickLang($this->load($file), $lang);
            $cache->savePageHtml(
                strtr($artifact, ['{lang}' => $lang]),
                $twig->render('seite.html.twig', [
                    'title' => $data['titel'],
                    'text' => $data['text'],
                    'seite' => basename($file, '.yaml'),
                ] + $base)
            );
        }
        $cache->savePageHtml(
            "privat/{$lang}/index.html",
            $twig->render('seite.html.twig', [
                'title' => $text['privat'],
                'text' => $text['privat'],
                'seite' => 'privat',
            ] + $base)
        );
        foreach (['not-found', 'token-invalid'] as $key) {
            $cache->saveErrorFragmentForLang(
                $key,
                $lang,
                $twig->render('error.html.twig', [
                    'title' => $text[$key],
                    'message' => $text[$key],
                ] + $base)
            );
        }
        $this->writeContactTemplate($lang, $text);
        $output->writeln("Testvorlage gerendert ({$lang}).");
    }

    /** @return array<string, string> */
    private function texte(string $lang): array
    {
        return self::TEXTE[$lang] ?? throw new \RuntimeException(
            "Testvorlage: keine Texte für Sprache {$lang}"
        );
    }

    /** @return array<string, mixed> */
    private function load(string $file): array
    {
        $path = $this->contentPath($file);
        if (!is_file($path)) {
            throw new \RuntimeException("Inhaltsdatei fehlt: {$path}");
        }
        $data = Yaml::parseFile($path);
        if (!is_array($data)) {
            throw new \RuntimeException("Ungültiges YAML: {$path}");
        }
        return $data;
    }

    /** @param array<string, string> $text */
    private function writeContactTemplate(
        string $lang,
        array $text
    ): void {
        $path = Path::join(
            $this->rootPath,
            'var',
            'cache',
            'templates',
            'contact',
            "{$lang}.twig"
        );
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0775, true);
        }
        $labels = [];
        foreach (['name', 'email', 'message', 'captcha'] as $feld) {
            $labels[$feld] = $text["label-{$feld}"];
        }
        $hash = json_encode(
            $labels,
            JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
        );
        file_put_contents(
            $path,
            "{% extends 'kontakt.html.twig' %}\n"
            . "{% set labels = {$hash} %}\n"
        );
    }

    private function contentPath(string $file): string
    {
        return Path::join($this->resolveContentBase(), $file);
    }
}
