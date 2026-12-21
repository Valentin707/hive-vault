<?php

namespace Tests\Feature\Http;

use Laravel\Socialite\Facades\Socialite;
use Tests\TestCase;

class SecurityHeadersTest extends TestCase
{
    public function test_web_responses_include_the_security_headers_and_content_policy(): void
    {
        Socialite::fake('hive');

        $response = $this->get(route('login'));

        $response->assertRedirect();
        $response->assertHeader('X-Frame-Options', 'DENY');
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('Referrer-Policy', 'no-referrer');
        $response->assertHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');

        $contentSecurityPolicy = $response->headers->get('Content-Security-Policy');

        $this->assertIsString($contentSecurityPolicy);
        $this->assertStringContainsString("default-src 'self'", $contentSecurityPolicy);
        $this->assertStringContainsString("script-src-attr 'none'", $contentSecurityPolicy);
        $this->assertStringContainsString("frame-ancestors 'none'", $contentSecurityPolicy);
        $this->assertStringContainsString("'nonce-", $contentSecurityPolicy);
    }
}
