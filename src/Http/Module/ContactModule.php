<?php

namespace App\Http\Module;

use App\Http\Actions\CaptchaPngAction;
use App\Http\Actions\ContactFormAction;
use App\Http\Actions\ContactSubmitAction;
use App\Http\AppContext;
use App\Http\Contact\ContactForm;
use App\Http\Contact\ContactHtmlMarkers;
use App\Http\Contact\ContactMessages;
use App\Http\Contact\ContactView;
use App\Http\Contact\HtmlContactView;
use App\Http\Contact\TwigContactView;
use App\Http\Lang\RequestLangResolver;
use App\Http\Middleware\LangMiddleware;
use App\Http\Task\TaskHandler;
use App\Http\Templating\TwigFactory;
use Psr\Container\ContainerInterface;
use Slim\Interfaces\RouteCollectorProxyInterface;

/**
 * Kontakt: Formular (GET) und Versand (POST) am erklärten Pfad, dazu
 * das CAPTCHA-Bild unter /captcha.png.
 */
final class ContactModule implements SiteModule
{
    /**
     * @param RouteCollectorProxyInterface<ContainerInterface|null> $routes
     * @param array<string, mixed> $entry Eintrag aus modules in site.yaml
     */
    public function register(
        RouteCollectorProxyInterface $routes,
        AppContext $context,
        array $entry
    ): void {
        $path = (string) $entry['path'];
        $lang = new LangMiddleware($context);
        $form = ContactForm::load(
            $context->templateRoot,
            $context->packageRoot
        );
        $messages = ContactMessages::load(
            $context->templateRoot,
            $context->packageRoot,
            $form,
            (new RequestLangResolver($context))->supportedLangs()
        );
        $view = self::view($context, $entry, $form, $messages);
        $routes->get(
            $path,
            new ContactFormAction($context, $form, $messages, $view)
        )
            ->setName('contact.form')
            ->add($lang);
        $routes->post(
            $path,
            new ContactSubmitAction($context, $form, $messages, $view)
        )
            ->setName('contact.submit')
            ->add($lang);
        $routes->get('/captcha.png', new CaptchaPngAction($context))
            ->setName('captcha.png');
    }

    /**
     * @param array<string, mixed> $entry Eintrag aus modules in site.yaml
     * @return list<TaskHandler>
     */
    public function taskHandlers(AppContext $context, array $entry): array
    {
        return [];
    }

    /**
     * Darstellung nach view des Eintrags: html mit den Artefakten form
     * und sent, sonst Twig.
     *
     * @param array<string, mixed> $entry Eintrag aus modules in site.yaml
     */
    private static function view(
        AppContext $context,
        array $entry,
        ContactForm $form,
        ContactMessages $messages
    ): ContactView {
        if (($entry['view'] ?? 'twig') !== 'html') {
            if ($context->twig === null) {
                throw new \RuntimeException(
                    "Vorlage {$context->templateRoot} ohne templates/: "
                        . 'Kontakt im Modus twig braucht templates/'
                );
            }
            return new TwigContactView(
                $context,
                $context->twig,
                $messages,
                $form
            );
        }
        return new HtmlContactView(
            $context->htmlCache,
            new ContactHtmlMarkers($form),
            (string) $entry['form'],
            (string) $entry['sent'],
            TwigFactory::prefixedPath(
                (string) $context->config->get('APP_BASE_PATH'),
                (string) $entry['path']
            )
        );
    }
}
