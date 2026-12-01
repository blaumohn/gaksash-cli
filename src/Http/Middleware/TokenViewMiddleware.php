<?php

namespace App\Http\Middleware;

use App\Http\AppContext;
use App\Http\ResponseHelper;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class TokenViewMiddleware implements MiddlewareInterface
{
    public function __construct(private readonly AppContext $context)
    {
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
        if ($profile === '' || !$tokens->verify($profile, $token)) {
            return ResponseHelper::errorFragment(
                $response,
                $cache,
                'token-invalid',
                $lang,
                403
            );
        }

        $html = $cache->getPrivateHtmlForLang($profile, $lang);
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
