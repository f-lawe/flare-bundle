<?php

declare(strict_types=1);

namespace Flawe\FlareBundle\Tests\Fixtures;

use Symfony\Component\HttpFoundation\Response;

final class HelloController
{
    public function __invoke(): Response
    {
        return new Response('Hello', 200);
    }
}
