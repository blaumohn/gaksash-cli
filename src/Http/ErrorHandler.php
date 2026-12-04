<?php

namespace App\Http;

use App\Http\Lang\ErrorTexts;
use App\Http\Lang\RequestLangResolver;
use App\Http\Storage\StorageException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Exception\HttpNotFoundException;
use Slim\Psr7\Response;
use Throwable;

final class ErrorHandler
{
    private AppContext $context;
    private RequestLangResolver $langResolver;

    public function __construct(AppContext $context)
    {
        $this->context = $context;
        $this->langResolver = new RequestLangResolver($context);
    }

    public function __invoke(
        ServerRequestInterface $request,
        Throwable $exception,
        bool $displayErrorDetails,
        bool $logErrors,
        bool $logErrorDetails
    ): ResponseInterface {
        if ($logErrors) {
            $this->context->logger->error($exception->getMessage(), [
                'url'       => (string) $request->getUri(),
                'exception' => $exception,
            ]);
        }

        $lang = $this->resolveLang($request);
        if ($lang === null) {
            return $this->renderAllLangsError(
                $exception,
                $displayErrorDetails
            );
        }

        if ($exception instanceof HttpNotFoundException) {
            return $this->renderCachedError('not-found', $lang, 404);
        }

        return $this->renderServerError($exception, $displayErrorDetails, $lang);
    }

    private function renderServerError(Throwable $exception, bool $displayErrorDetails, string $lang): ResponseInterface
    {
        $key = $exception instanceof StorageException
            ? 'storage'
            : 'generic';
        $message = ErrorTexts::text($key, $lang);

        if ($displayErrorDetails) {
            $message .= ' ' . $exception->getMessage();
        }

        try {
            $html = $this->context->pageView->error(
                $lang,
                ErrorTexts::text('title', $lang),
                $message
            );
        } catch (Throwable $viewError) {
            $this->context->logger->error(
                'Fehlerseite nicht darstellbar, feste Minimalseite: '
                    . $viewError->getMessage(),
                ['exception' => $viewError]
            );
            $html = $this->minimalPage($lang);
        }

        return ResponseHelper::html(new Response(), $html, 500);
    }

    /** Rückfall ohne Twig und Artefakt, wenn die Fehlerseite fehlt. */
    private function minimalPage(string $lang): string
    {
        $title = htmlspecialchars(ErrorTexts::text('title', $lang));
        $lang = htmlspecialchars($lang);
        return "<!DOCTYPE html>\n"
            . "<html lang=\"{$lang}\"><head><meta charset=\"utf-8\">"
            . "<title>{$title}</title></head>"
            . "<body><h1>{$title}</h1></body></html>\n";
    }

    /**
     * Ohne erkannte Sprache: Titel und Meldung in jeder Sprache aus
     * CONTENT_LANGS, 404 für unbekannte Adressen, sonst 500.
     */
    private function renderAllLangsError(
        Throwable $exception,
        bool $displayErrorDetails
    ): ResponseInterface {
        if ($exception instanceof HttpNotFoundException) {
            $status = 404;
            $titleKey = 'not_found_title';
            $messageKey = 'not_found';
            $detail = '';
        } else {
            $status = 500;
            $titleKey = 'title';
            $messageKey = $exception instanceof StorageException
                ? 'storage'
                : 'generic';
            $detail = $displayErrorDetails
                ? $exception->getMessage()
                : '';
        }

        $blocks = [];
        foreach ($this->langResolver->supportedLangs() as $lang) {
            $blocks[] = [
                'lang' => $lang,
                'title' => ErrorTexts::text($titleKey, $lang),
                'message' => ErrorTexts::text($messageKey, $lang),
            ];
        }

        try {
            $html = $this->context->pageView->allLangsError(
                $blocks,
                $detail
            );
        } catch (Throwable $viewError) {
            $this->context->logger->error(
                'Fehlerseite nicht darstellbar, feste Minimalseite: '
                    . $viewError->getMessage(),
                ['exception' => $viewError]
            );
            $html = $this->minimalAllLangsPage($blocks, $detail);
        }

        return ResponseHelper::html(new Response(), $html, $status);
    }

    /**
     * Rückfall ohne Twig und Artefakt für alle Sprachen: html mit
     * lang="mul", je Sprache ein Block mit eigenem lang.
     *
     * @param list<array{lang: string, title: string, message: string}> $blocks
     */
    private function minimalAllLangsPage(
        array $blocks,
        string $detail
    ): string {
        $titles = [];
        $body = '';
        foreach ($blocks as $block) {
            $titles[] = $block['title'];
            $lang = htmlspecialchars($block['lang']);
            $title = htmlspecialchars($block['title']);
            $message = htmlspecialchars($block['message']);
            $body .= "<section lang=\"{$lang}\"><h1>{$title}</h1>"
                . "<p>{$message}</p></section>";
        }
        if ($detail !== '') {
            $body .= '<p data-error-detail>'
                . htmlspecialchars($detail) . '</p>';
        }
        $title = htmlspecialchars(implode(' / ', $titles));
        return "<!DOCTYPE html>\n"
            . '<html lang="mul"><head><meta charset="utf-8">'
            . '<meta name="viewport" '
            . 'content="width=device-width, initial-scale=1">'
            . "<title>{$title}</title></head>"
            . "<body>{$body}</body></html>\n";
    }

    private function renderCachedError(string $key, string $lang, int $status): ResponseInterface
    {
        $html = $this->context->htmlCache->getErrorFragmentForLang($key, $lang);
        if ($html === null) {
            throw new \RuntimeException("Error-Fragment fehlt ({$key}, {$lang}). ErrorRenderer muss zuerst laufen.");
        }
        return ResponseHelper::html(new Response(), $html, $status);
    }

    /** Attribut, sonst Adresse oder Accept-Language, sonst null. */
    private function resolveLang(
        ServerRequestInterface $request
    ): ?string {
        $attribute = $request->getAttribute('lang');
        if (is_string($attribute) && $attribute !== '') {
            return $attribute;
        }

        return $this->langResolver->resolve($request);
    }
}
