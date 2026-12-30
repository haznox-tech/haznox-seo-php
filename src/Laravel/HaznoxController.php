<?php

declare(strict_types=1);

namespace Haznox\Seo\Laravel;

use Haznox\Seo\Handler;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class HaznoxController
{
    public function __invoke(Request $request, Handler $handler): Response
    {
        $headers = array_map(static fn (array $values): string => (string) ($values[0] ?? ''), $request->headers->all());
        $result = $handler->handle($request->getMethod(), $request->getRequestUri(), $headers, $request->getContent());
        return new Response($result->body, $result->status, $result->headers);
    }
}
