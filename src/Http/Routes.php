<?php

namespace App\Http;

use App\Http\Actions\TaskAction;
use App\Http\Actions\CaptchaPngAction;
use App\Http\Actions\ContactFormAction;
use App\Http\Actions\ContactSubmitAction;
use App\Http\Actions\PageAction;
use App\Http\Contact\ContactForm;
use App\Http\Contact\ContactHtmlMarkers;
use App\Http\Contact\ContactMessages;
use App\Http\Contact\ContactView;
use App\Http\Contact\HtmlContactView;
use App\Http\Contact\TwigContactView;
use App\Http\Lang\RequestLangResolver;
use App\Http\Middleware\LangMiddleware;
use App\Http\Middleware\TokenViewMiddleware;
use App\Http\Templating\TwigFactory;
use Slim\App;

final class Routes
{
    public static function register(App $app, AppContext $context): void
    {
        $lang = new LangMiddleware($context);

        $site = $context->site;

        $contact = $site->modulePath('contact');
        if ($contact !== null) {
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
            $view = self::contactView(
                $context,
                $site,
                $form,
                $messages
            );
            $app->get(
                $contact,
                new ContactFormAction($context, $form, $messages, $view)
            )
                ->setName('contact.form')
                ->add($lang);
            $app->post(
                $contact,
                new ContactSubmitAction(
                    $context,
                    $form,
                    $messages,
                    $view
                )
            )
                ->setName('contact.submit')
                ->add($lang);
        }

        foreach ($site->pages() as $page) {
            $path = str_replace('{slug}', '{slug:[A-Za-z0-9_-]+}', $page['path']);
            $route = $app->get($path, new PageAction($context, $page['artifact']));
            if ($page['private_artifact'] !== null) {
                $route->add(new TokenViewMiddleware(
                    $context,
                    $page['private_artifact']
                ));
            }
            $route->add($lang);
        }

        $app->get('/captcha.png', new CaptchaPngAction($context))
            ->setName('captcha.png');

        $app->get('/tasks/dispatch', new TaskAction($context))
            ->setName('task.dispatch');
    }

    /** Darstellung des Kontakt-Moduls nach view der Site-Definition. */
    private static function contactView(
        AppContext $context,
        SiteDefinition $site,
        ContactForm $form,
        ContactMessages $messages
    ): ContactView {
        $html = $site->moduleHtml('contact');
        if ($html === null) {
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
            $html['form'],
            $html['sent'],
            TwigFactory::prefixedPath(
                (string) $context->config->get('APP_BASE_PATH'),
                (string) $site->modulePath('contact')
            )
        );
    }
}
