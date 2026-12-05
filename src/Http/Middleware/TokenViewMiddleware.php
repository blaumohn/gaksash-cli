<?php

namespace App\Http\Middleware;

use App\Http\AppContext;
use App\Http\ResponseHelper;
use App\Http\Security\SiteTokenSubjectResolver;
use App\Http\Security\TokenService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Token-Seite: Mit token liefert sie das private Artefakt der Seite
 * (Muster aus private_artifact mit {profile} und {lang}), ohne token
 * die öffentliche Seite.
 */
final class TokenViewMiddleware implements MiddlewareInterface
{
    public function __construct(
        private readonly AppContext $context,
        private readonly string $privateArtifact
    ) {
    }

    public function process(
        ServerRequestInterface $request,
        RequestHandlerInterface $handler
    ): ResponseInterface {
        $params = $request->getQueryParams();
        $token = (string) ($params['token'] ?? '');
        if ($token === '') {
            return $handler->handle($request);
        }

        $lang = (string) $request->getAttribute('lang');
        $response = $this->context->responseFactory->createResponse();
        $tokens = $this->context->tokenService;
        $cache = $this->context->htmlCache;
        $profile = (string) ($params['profile'] ?? '');
        if ($profile === '') {
            $profile = $tokens->findProfileForToken($token) ?? '';
        }
        if (
            !TokenService::isValidProfile($profile)
            || !$tokens->verify($profile, $token)
        ) {
            return ResponseHelper::errorFragment(
                $response,
                $cache,
                'token-invalid',
                $lang,
                403
            );
        }

        $html = $cache->getPageHtml(
            SiteTokenSubjectResolver::artifactPath(
                $this->privateArtifact,
                $profile,
                $lang
            )
        );
        if ($html === null) {
            return ResponseHelper::errorFragment(
                $response,
                $cache,
                'not-found',
                $lang,
                404
            );
        }
        return ResponseHelper::html($response, $html);
    }
}
