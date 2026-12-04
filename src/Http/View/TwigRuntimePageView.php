<?php

namespace App\Http\View;

use App\Http\SiteHtmlCache;
use RuntimeException;
use Twig\Environment;

/**
 * Twig-Weg: Sprachauswahl aus lang-select.html.twig mit Titel und
 * Meldung aus dem HTML-Cache, Fehlerseite aus error.html.twig mit Kopf
 * und Fuß der Site. Die Fehlerseite trägt ihre Sprache als lang; die
 * Sprachauswahl gilt allen Sprachen und übergibt kein lang.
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
}
