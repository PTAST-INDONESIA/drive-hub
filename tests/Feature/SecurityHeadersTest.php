<?php

namespace Tests\Feature;

use Tests\TestCase;

class SecurityHeadersTest extends TestCase
{
    public function test_web_and_api_responses_include_standard_security_headers(): void
    {
        foreach (['/login', '/api/v1/status'] as $path) {
            $response = $this->get($path);

            $response->assertOk()
                ->assertHeader('X-Content-Type-Options', 'nosniff')
                ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
                ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
                ->assertHeader('Permissions-Policy', 'camera=(), microphone=(), payment=(), usb=(), geolocation=(self)')
                ->assertHeaderMissing('Strict-Transport-Security');
        }
    }

    public function test_hsts_header_is_only_sent_for_secure_production_requests(): void
    {
        $originalEnv = $this->app['env'];

        try {
            $this->app['env'] = 'production';

            $this->get('http://localhost/login')
                ->assertOk()
                ->assertHeaderMissing('Strict-Transport-Security');

            $this->get('https://localhost/login')
                ->assertOk()
                ->assertHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        } finally {
            $this->app['env'] = $originalEnv;
        }
    }
}
