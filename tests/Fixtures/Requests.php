<?php

declare(strict_types=1);

namespace Tomvondracek\LlmsTxt\Tests\Fixtures;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

final class Requests
{
    /**
     * Not with the constructor's argument, which Symfony 6.4 doesn't have.
     */
    public static function stack(?Request $request = null): RequestStack
    {
        $stack = new RequestStack();
        if ($request instanceof Request) {
            $stack->push($request);
        }

        return $stack;
    }
}
