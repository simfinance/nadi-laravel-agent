<?php

namespace Nadi\LaravelAgent\Tests\Unit;

use Illuminate\Http\Request;
use Nadi\LaravelAgent\Http\Middleware\AuthorizeNadiRequest;
use Orchestra\Testbench\TestCase;
use Symfony\Component\HttpFoundation\Response;

class AuthorizeNadiRequestTest extends TestCase
{
    public function test_it_allows_agent_requests_when_bridge_is_enabled_without_credentials(): void
    {
        config([
            'nadi-agent.enabled' => true,
            'nadi-agent.allowed_ips' => [],
            'nadi-agent.credential_file' => null,
        ]);

        $request = Request::create(
            '/_nadi/v1/health',
            'GET',
            [],
            [],
            [],
            ['REMOTE_ADDR' => '127.0.0.1']
        );

        $response = (new AuthorizeNadiRequest())->handle(
            $request,
            static fn (): Response => new Response('authorized')
        );

        self::assertSame(200, $response->getStatusCode());
    }

    public function test_it_rejects_requests_when_bridge_is_disabled(): void
    {
        config([
            'nadi-agent.enabled' => false,
        ]);

        $request = Request::create('/_nadi/v1/health', 'GET');

        $response = (new AuthorizeNadiRequest())->handle(
            $request,
            static fn (): Response => new Response('authorized')
        );

        self::assertSame(503, $response->getStatusCode());
    }
}
