<?php

namespace App\Http\View;

use App\Http\SiteHtmlCache;
use RuntimeException;
use Twig\Environment;

/**
 * Twig-Weg: Sprachauswahl aus lang-select.html.twig mit Titel und
 * Meldung aus dem HTML-Cache, Fehlerseite aus error.html.twig mit Kopf
 * und Fuß der Site, Fehlerseite ohne erkannte Sprache aus
 * error-all-langs.html.twig ohne Kopf und Fuß. Die Fehlerseite trägt
 * ihre Sprache als lang; Sprachauswahl und Fehlerseite ohne Sprache
 * gelten allen Sprachen und übergeben kein lang; base.html.twig setzt
 * dann lang="mul".
 */
final class TwigRuntimePageView implements RuntimePageView
{
    public function __construct(
        private readonly Environment $twig,
        private readonly SiteHtmlCache $htmlCache
    ) {
    }

    public function langSelect(array $hrefs): string
    {
        $messageHtml = $this->htmlCache->getLangSelectMessage();
        $title = $this->htmlCache->getLangSelectTitle();
        if ($messageHtml === null || $title === null) {
            throw new RuntimeException(
                'Lang-Select-Fragment fehlt. '
                    . 'LangSelectRenderer muss zuerst laufen.'
            );
        }

        $items = [];
        foreach ($hrefs as $lang => $href) {
            $items[] = [
                'code' => strtoupper($lang),
                'href' => $href,
            ];
        }

        return $this->twig->render('lang-select.html.twig', [
            'title' => $title,
            'message_html' => $messageHtml,
            'lang_items' => $items,
        ]);
    }

    public function error(
        string $lang,
        string $title,
        string $message
    ): string {
        $base = PageViewBuilder::base(
            $this->htmlCache->getHeaderFragmentForLang($lang),
            $this->htmlCache->getFooterFragmentForLang($lang)
        );
        return $this->twig->render('error.html.twig', [
            'lang' => $lang,
            'title' => $title,
            'message' => $message,
        ] + $base);
    }

    public function allLangsError(array $blocks, string $detail): string
    {
        return $this->twig->render('error-all-langs.html.twig', [
            'title' => implode(' / ', array_column($blocks, 'title')),
            'blocks' => $blocks,
            'detail' => $detail,
            'site_header' => '',
            'site_footer' => '',
        ]);
    }
}
