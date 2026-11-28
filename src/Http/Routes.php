<?php

namespace App\Http;

use App\Http\Actions\TaskAction;
use App\Http\Actions\CaptchaPngAction;
use App\Http\Actions\ContactFormAction;
use App\Http\Actions\ContactSubmitAction;
use App\Http\Actions\PageAction;
use App\Http\Contact\ContactForm;
use App\Http\Contact\ContactMessages;
use App\Http\Lang\RequestLangResolver;
use App\Http\Middleware\LangMiddleware;
use App\Http\Middleware\TokenViewMiddleware;
use Slim\App;

final class Routes
{
    public static function register(App $app, AppContext $context): void
    {
        $lang = new LangMiddleware($context);

        $site = SiteDefinition::load(
            $context->templateRoot,
            $context->appRoot
        );

        $contact = $site->modulePath('contact');
        if ($contact !== null) {
            $form = ContactForm::load(
                $context->templateRoot,
                $context->appRoot
            );
            $messages = ContactMessages::load(
                $context->templateRoot,
                $context->appRoot,
                $form,
                (new RequestLangResolver($context))->supportedLangs()
            );
            $app->get(
                $contact,
                new ContactFormAction($context, $form, $messages)
            )
                ->setName('contact.form')
                ->add($lang);
            $app->post(
                $contact,
                new ContactSubmitAction($context, $form, $messages)
            )
                ->setName('contact.submit')
                ->add($lang);
        }

        foreach ($site->pages() as $page) {
            $path = str_replace('{slug}', '{slug:[A-Za-z0-9_-]+}', $page['path']);
            $route = $app->get($path, new PageAction($context, $page['artifact']));
            if ($page['token_view']) {
                $route->add(new TokenViewMiddleware($context));
            }
            $route->add($lang);
        }

        $app->get('/captcha.png', new CaptchaPngAction($context))
            ->setName('captcha.png');

        $app->get('/tasks/dispatch', new TaskAction($context))
            ->setName('task.dispatch');
    }
}
