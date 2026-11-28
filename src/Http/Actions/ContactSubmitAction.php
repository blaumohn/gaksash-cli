<?php

namespace App\Http\Actions;

use App\Http\AppContext;
use App\Http\Contact\ContactForm;
use App\Http\Contact\ContactMessages;
use App\Http\ResponseHelper;
use App\Http\View\PageViewBuilder;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class ContactSubmitAction
{
    public function __construct(
        private readonly AppContext $context,
        private readonly ContactForm $form,
        private readonly ContactMessages $messages
    ) {
    }

    public function __invoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $trustProxy = (bool) $this->context->config->get('TRUST_PROXY');
        $ip = $this->context->ipResolver->resolve($request, $trustProxy);
        $ipHash = $this->context->ipHashService->hashIp($ip);

        $window = (int) $this->context->config->get('RATE_LIMIT_WINDOW_SECONDS');
        $maxPost = (int) $this->context->config->get('CONTACT_MAX_POST');

        if (!$this->context->rateLimiter->allow('contact_post_' . $ipHash, $maxPost, $window)) {
            return $this->renderRateLimit($request, $response);
        }

        $data = $request->getParsedBody();
        $data = is_array($data) ? $data : [];
        $captcha = $this->extractFormData($data);
        $values = $this->form->extract($data);

        $captchaOk = $this->isCaptchaValid($captcha, $ipHash);

        if (!$this->form->isValid($values) || !$captchaOk) {
            return $this->renderFormError(
                $request,
                $response,
                $ipHash,
                $values,
                $captcha,
                $captchaOk
            );
        }

        $lang = (string) $request->getAttribute('lang');
        $mail = $this->messages->mailMessage($values);
        if (!$this->context->mailService->send($mail)) {
            return $this->renderContactForm(
                $request,
                $response,
                $ipHash,
                $values,
                $this->messages->text('send_failed', $lang),
                500
            );
        }

        $base = PageViewBuilder::base(
            $this->context->htmlCache->getHeaderFragmentForLang($lang),
            $this->context->htmlCache->getFooterFragmentForLang($lang)
        );
        $html = $this->context->twig->render('contact_ok.html.twig', [
            'title' => $this->messages->text('title', $lang),
            'sent' => $values,
        ] + $base);

        return ResponseHelper::html($response, $html);
    }

    private function renderRateLimit(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $lang = (string) $request->getAttribute('lang');
        $base = PageViewBuilder::base(
            $this->context->htmlCache->getHeaderFragmentForLang($lang),
            $this->context->htmlCache->getFooterFragmentForLang($lang)
        );
        $html = $this->context->twig->render('error.html.twig', [
            'title' => $this->messages->text('rate_limited_title', $lang),
            'message' => $this->messages->text('rate_limited_text', $lang),
        ] + $base);
        return ResponseHelper::html($response, $html, 429);
    }

    /**
     * @param array<mixed> $data
     * @return array{captcha_id: string, captcha_answer: string}
     */
    private function extractFormData(array $data): array
    {
        return [
            'captcha_id' => trim((string) ($data['captcha_id'] ?? '')),
            'captcha_answer' => trim((string) ($data['captcha_answer'] ?? '')),
        ];
    }

    /** @param array{captcha_id: string, captcha_answer: string} $form */
    private function isCaptchaValid(array $form, string $ipHash): bool
    {
        if ($form['captcha_id'] === '' || $form['captcha_answer'] === '') {
            return false;
        }

        return $this->context->captchaService->verify(
            $form['captcha_id'],
            $form['captcha_answer'],
            $ipHash
        );
    }

    /**
     * @param array<string, string> $values
     * @param array{captcha_id: string, captcha_answer: string} $captcha
     */
    private function renderFormError(
        ServerRequestInterface $request,
        ResponseInterface $response,
        string $ipHash,
        array $values,
        array $captcha,
        bool $captchaOk
    ): ResponseInterface {
        $isDeployHint = !$captchaOk
            && $this->isLikelyDeployCase($captcha['captcha_id']);
        $lang = (string) $request->getAttribute('lang');
        $error = $this->messages->text(
            $isDeployHint ? 'session_expired' : 'invalid',
            $lang
        );
        $status = 400;
        return $this->renderContactForm(
            $request,
            $response,
            $ipHash,
            $values,
            $error,
            $status
        );
    }

    private function isLikelyDeployCase(string $captchaId): bool
    {
        $ts = $this->context->captchaService->parseIdTimestamp($captchaId);
        if ($ts === null) {
            return false;
        }
        $ttl = (int) $this->context->config->get('CAPTCHA_TTL_SECONDS');
        if ((time() - $ts) > $ttl) {
            return false;
        }
        return $this->context->captchaService->getChallenge($captchaId) === null;
    }

    /** @param array<string, string> $values */
    private function renderContactForm(
        ServerRequestInterface $request,
        ResponseInterface $response,
        string $ipHash,
        array $values,
        string $error,
        int $status
    ): ResponseInterface {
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
                'show_error' => true,
                'error_text' => $error,
                'captcha_id' => $captchaId,
                'captcha_url' => $captchaUrl,
                'values' => $values,
            ],
        ] + $base);
        return ResponseHelper::html($response, $html, $status);
    }
}
