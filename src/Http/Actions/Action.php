<?php

namespace App\Http\Actions;

use App\Http\AppContext;
use App\Http\ResponseHelper;
use Psr\Http\Message\ResponseInterface;

abstract class Action
{
    public function __construct(protected AppContext $context)
    {
    }

    protected function renderError(ResponseInterface $response, string $key, string $lang, int $status): ResponseInterface
    {
        return ResponseHelper::errorFragment(
            $response,
            $this->context->htmlCache,
            $key,
            $lang,
            $status
        );
    }

    protected function notFound(ResponseInterface $response, string $lang): ResponseInterface
    {
        return $this->renderError($response, 'not-found', $lang, 404);
    }
}
