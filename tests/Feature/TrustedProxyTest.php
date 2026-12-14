<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Behind a tunnel on this machine (cloudflared, ngrok) the browser speaks HTTPS to the tunnel and
 * the tunnel speaks HTTP to `php artisan serve`. Laravel must build https:// links from the
 * tunnel's forwarded headers, or browsers block the page's CSS and JS as mixed content.
 * Only a proxy on this machine is trusted; anyone else's forwarded headers are ignored.
 */
class TrustedProxyTest extends TestCase
{
    private const HEADERS = ['X-Forwarded-Proto' => 'https', 'X-Forwarded-Host' => 'demo.trycloudflare.com', 'X-Forwarded-Port' => '443'];

    public function test_links_use_the_tunnel_s_https_address(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
            ->withHeaders(self::HEADERS)
            ->get('/')
            ->assertOk()
            ->assertSee('https://demo.trycloudflare.com/css/dutycalc.css', false);
    }

    public function test_forwarded_headers_from_other_machines_are_ignored(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
            ->withHeaders(self::HEADERS)
            ->get('/')
            ->assertOk()
            ->assertDontSee('demo.trycloudflare.com', false);
    }
}
