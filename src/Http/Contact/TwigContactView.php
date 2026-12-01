<?php

namespace App\Http\Contact;

use App\Http\AppContext;
use App\Http\View\PageViewBuilder;

/**
 * Twig-Modus: Formular aus der halb-statischen Vorlage
 * @generated/contact/<lang>.twig, Bestätigung aus
 * contact_ok.html.twig, jeweils mit Kopf und Fuß der Site.
 */
final class TwigContactView implements ContactView
{
    public function __construct(
        private readonly AppContext $context,
        private readonly ContactMessages $messages,
        private readonly ContactForm $contactForm
    ) {
    }

    public function form(
        string $lang,
        array $values,
        string $captchaId,
        string $captchaUrl,
        ?string $error
    ): string {
        $template = "@generated/contact/{$lang}.twig";
        return $this->context->twig->render($template, [
            'title' => $this->messages->text('title', $lang),
            'form' => [
                'show_error' => $error !== null,
                'error_text' => $error ?? '',
                'captcha_id' => $captchaId,
                'captcha_url' => $captchaUrl,
                'values' => $values,
                'fields' => array_column(
                    $this->contactForm->fields(),
                    'name'
                ),
            ],
        ] + $this->base($lang));
    }

    public function sent(string $lang, array $values): string
    {
        return $this->context->twig->render('contact_ok.html.twig', [
            'title' => $this->messages->text('title', $lang),
            'sent' => $values,
        ] + $this->base($lang));
    }

    /** @return array<string, ?string> */
    private function base(string $lang): array
    {
        return PageViewBuilder::base(
            $this->context->htmlCache->getHeaderFragmentForLang($lang),
            $this->context->htmlCache->getFooterFragmentForLang($lang)
        );
    }
}
