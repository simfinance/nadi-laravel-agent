<?php

namespace Nadi\LaravelAgent\Tests\Unit;

use Illuminate\Http\Request;
use Nadi\LaravelAgent\Http\Middleware\AuthorizeNadiRequest;
use Orchestra\Testbench\TestCase;
use Symfony\Component\HttpFoundation\Response;

class AuthorizeNadiRequestCredentialFileTest extends TestCase
{
    public function test_it_does_not_require_an_application_credential_file(): void
    {
        config([
            'nadi-agent.enabled' => true,
            'nadi-agent.credential_file' => null,
            'nadi-agent.allowed_ips' => [],
        ]);

        $request = Request::create('/_nadi/v1/health', 'GET');

        $response = (new AuthorizeNadiRequest())->handle(
            $request,
            static fn (): Response => new Response('authorized')
        );

        self::assertSame(200, $response->getStatusCode());
    }
}
