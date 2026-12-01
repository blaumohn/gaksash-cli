<?php

namespace App\Http\Actions;

use App\Http\AppContext;
use App\Http\ResponseHelper;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class PageAction extends Action
{
    public function __construct(
        AppContext $context,
        private readonly string $artifact
    ) {
        parent::__construct($context);
    }

    public function __invoke(
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args
    ): ResponseInterface {
        $lang = (string) $request->getAttribute('lang');
        $path = strtr($this->artifact, [
            '{lang}' => $lang,
            '{slug}' => $args['slug'] ?? '',
        ]);
        $html = $this->context->htmlCache->getPageHtml($path);
        if ($html === null) {
            return $this->notFound($response, $lang);
        }

        return ResponseHelper::html($response, $html);
    }
}
