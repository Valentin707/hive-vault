<?php

namespace Tests\Feature\Services\Socialite;

use App\Services\Socialite\HiveProvider;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Http\Request;
use Tests\TestCase;

class HiveProviderTest extends TestCase
{
    public function test_authorization_redirect_uses_the_hive_endpoint_and_callback_parameters(): void
    {
        $history = [];
        $provider = $this->makeProvider(
            Request::create('https://vault.example.test/auth/callback'),
            [],
            $history,
        );

        $response = $provider->stateless()->redirect();
        $targetUrl = $response->getTargetUrl();
        parse_str((string) parse_url($targetUrl, PHP_URL_QUERY), $query);

        $this->assertSame('https', parse_url($targetUrl, PHP_URL_SCHEME));
        $this->assertSame('hub.example.test', parse_url($targetUrl, PHP_URL_HOST));
        $this->assertSame('/oauth/authorize', parse_url($targetUrl, PHP_URL_PATH));
        $this->assertSame('hive-client', $query['client_id']);
        $this->assertSame('https://vault.example.test/auth/callback', $query['redirect_uri']);
        $this->assertSame('code', $query['response_type']);
    }

    public function test_callback_exchanges_code_and_maps_hive_user_data(): void
    {
        $history = [];
        $provider = $this->makeProvider(
            Request::create('https://vault.example.test/auth/callback?code=callback-code'),
            [
                new Response(200, ['Content-Type' => 'application/json'], json_encode([
                    'access_token' => 'hive-access-token',
                    'refresh_token' => 'hive-refresh-token',
                    'expires_in' => 3600,
                ], JSON_THROW_ON_ERROR)),
                new Response(200, ['Content-Type' => 'application/json'], json_encode([
                    'data' => [
                        'id' => 'hive-user-id',
                        'name' => 'Hive User',
                        'email' => 'hive-user@example.test',
                    ],
                ], JSON_THROW_ON_ERROR)),
            ],
            $history,
        );

        $user = $provider->stateless()->user();

        $this->assertSame('hive-user-id', $user->getId());
        $this->assertSame('Hive User', $user->getName());
        $this->assertSame('hive-user@example.test', $user->getEmail());
        $this->assertSame('hive-access-token', $user->token);
        $this->assertSame('POST', $history[0]['request']->getMethod());
        $this->assertSame('/oauth/token', parse_url((string) $history[0]['request']->getUri(), PHP_URL_PATH));
        $this->assertSame('GET', $history[1]['request']->getMethod());
        $this->assertSame('/api/user', parse_url((string) $history[1]['request']->getUri(), PHP_URL_PATH));
        $this->assertSame('Bearer hive-access-token', $history[1]['request']->getHeaderLine('Authorization'));
    }

    /**
     * @param  list<Response>  $responses
     * @param  list<array<string, mixed>>  $history
     */
    private function makeProvider(Request $request, array $responses, array &$history): HiveProvider
    {
        $handler = HandlerStack::create(new MockHandler($responses));
        $handler->push(Middleware::history($history));

        return new HiveProvider(
            $request,
            'hive-client',
            'hive-client-secret',
            'https://vault.example.test/auth/callback',
            'https://hub.example.test/',
            ['handler' => $handler],
        );
    }
}
