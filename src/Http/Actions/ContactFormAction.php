<?php

namespace App\Http\Actions;

use App\Http\AppContext;
use App\Http\Contact\ContactForm;
use App\Http\Contact\ContactMessages;
use App\Http\ResponseHelper;
use App\Http\View\PageViewBuilder;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class ContactFormAction
{
    public function __construct(
        private readonly AppContext $context,
        private readonly ContactForm $form,
        private readonly ContactMessages $messages
    ) {
    }

    public function __invoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $ipHash = $this->resolveIpHash($request);

        if ($this->isRateLimited($ipHash)) {
            return $this->renderError($request, $response, 429);
        }

        return $this->renderForm($request, $response, $ipHash, null);
    }

    private function resolveIpHash(ServerRequestInterface $request): string
    {
        $trustProxy = (bool) $this->context->config->get('TRUST_PROXY');
        $ip = $this->context->ipResolver->resolve($request, $trustProxy);
        return $this->context->ipHashService->hashIp($ip);
    }

    private function isRateLimited(string $ipHash): bool
    {
        $window = (int) $this->context->config->get('RATE_LIMIT_WINDOW_SECONDS');
        $maxGet = (int) $this->context->config->get('CAPTCHA_MAX_GET');
        return !$this->context->rateLimiter->allow('contact_get_' . $ipHash, $maxGet, $window);
    }

    private function renderError(ServerRequestInterface $request, ResponseInterface $response, int $status): ResponseInterface
    {
        $lang = (string) $request->getAttribute('lang');
        $base = PageViewBuilder::base(
            $this->context->htmlCache->getHeaderFragmentForLang($lang),
            $this->context->htmlCache->getFooterFragmentForLang($lang)
        );
        $messages = $this->messages;
        $html = $this->context->twig->render('error.html.twig', [
            'title' => $messages->text('rate_limited_title', $lang),
            'message' => $messages->text('rate_limited_text', $lang),
        ] + $base);
        return ResponseHelper::html($response, $html, $status);
    }

    private function renderForm(ServerRequestInterface $request, ResponseInterface $response, string $ipHash, ?string $error): ResponseInterface
    {
        $lang = (string) $request->getAttribute('lang');
        $base = PageViewBuilder::base(
            $this->context->htmlCache->getHeaderFragmentForLang($lang),
            $this->context->htmlCache->getFooterFragmentForLang($lang)
        );
        $challenge = $this->context->captchaService->createChallenge($ipHash);
        $captchaId = $challenge['captcha_id'];
        $captchaUrl = '/captcha.png?id=' . urlencode($captchaId);
        $html = $this->context->twig->render("@generated/contact/{$lang}.twig", [
            'title' => $this->messages->text('title', $lang),
            'form' => [
                'show_error' => $error !== null,
                'error_text' => $error ?? '',
                'captcha_id' => $captchaId,
                'captcha_url' => $captchaUrl,
                'values' => $this->form->emptyValues(),
            ],
        ] + $base);
        return ResponseHelper::html($response, $html);
    }
}
