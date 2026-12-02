<?php

namespace App\Http;

use App\Http\Lang\RequestLangResolver;
use App\Http\Storage\StorageException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Exception\HttpNotFoundException;
use Slim\Psr7\Response;
use Throwable;

final class ErrorHandler
{
    /** Rückfall ohne Twig und Artefakt, wenn die Fehlerseite fehlt. */
    private const MINIMAL_PAGE = "<!DOCTYPE html>\n"
        . '<html><head><meta charset="utf-8">'
        . '<title>Serverfehler</title></head>'
        . "<body><h1>Serverfehler</h1></body></html>\n";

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

        if ($exception instanceof HttpNotFoundException) {
            return $this->renderCachedError('not-found', $lang, 404);
        }

        return $this->renderServerError($exception, $displayErrorDetails, $lang);
    }

    private function renderServerError(Throwable $exception, bool $displayErrorDetails, string $lang): ResponseInterface
    {
        $message = 'Ein unerwarteter Fehler ist aufgetreten.';

        if ($exception instanceof StorageException) {
            $message = 'Datei konnte nicht gespeichert werden. Bitte Dateirechte prüfen.';
        }

        if ($displayErrorDetails) {
            $message .= ' ' . $exception->getMessage();
        }

        try {
            $html = $this->context->pageView->error(
                $lang,
                'Serverfehler',
                $message
            );
        } catch (Throwable $viewError) {
            $this->context->logger->error(
                'Fehlerseite nicht darstellbar, feste Minimalseite: '
                    . $viewError->getMessage(),
                ['exception' => $viewError]
            );
            $html = self::MINIMAL_PAGE;
        }

        return ResponseHelper::html(new Response(), $html, 500);
    }

    private function renderCachedError(string $key, string $lang, int $status): ResponseInterface
    {
        $html = $this->context->htmlCache->getErrorFragmentForLang($key, $lang);
        if ($html === null) {
            throw new \RuntimeException("Error-Fragment fehlt ({$key}, {$lang}). ErrorRenderer muss zuerst laufen.");
        }
        return ResponseHelper::html(new Response(), $html, $status);
    }

    private function resolveLang(ServerRequestInterface $request): string
    {
        $attribute = $request->getAttribute('lang');
        if (is_string($attribute) && $attribute !== '') {
            return $attribute;
        }

        $resolved = $this->langResolver->resolve($request);
        if ($resolved !== null) {
            return $resolved;
        }

        return $this->langResolver->supportedLangs()[0] ?? 'de';
    }
}
