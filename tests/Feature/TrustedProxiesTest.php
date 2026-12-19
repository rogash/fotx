<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class TrustedProxiesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Route::get('/_teste/ip', fn () => response()->json([
            'ip' => request()->ip(),
            'secure' => request()->isSecure(),
        ]));
    }

    public function test_client_ip_comes_from_cloudflare_forwarded_header(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '173.245.48.10'])
            ->withHeaders(['X-Forwarded-For' => '200.150.10.20', 'X-Forwarded-Proto' => 'https'])
            ->get('/_teste/ip')
            ->assertExactJson(['ip' => '200.150.10.20', 'secure' => true]);
    }

    public function test_cloudflare_ipv6_is_trusted(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '2606:4700::6810:1'])
            ->withHeaders(['X-Forwarded-For' => '200.150.10.20'])
            ->get('/_teste/ip')
            ->assertJsonPath('ip', '200.150.10.20');
    }

    public function test_local_proxy_behind_cloudflare_is_trusted(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
            ->withHeaders(['X-Forwarded-For' => '200.150.10.20, 173.245.48.10'])
            ->get('/_teste/ip')
            ->assertJsonPath('ip', '200.150.10.20');
    }

    public function test_forwarded_header_from_unknown_address_is_ignored(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '45.10.20.30'])
            ->withHeaders(['X-Forwarded-For' => '1.2.3.4', 'X-Forwarded-Proto' => 'https'])
            ->get('/_teste/ip')
            ->assertExactJson(['ip' => '45.10.20.30', 'secure' => false]);
    }

    public function test_spoofed_ip_before_cloudflare_is_not_used(): void
    {
        // O cliente pode mandar o próprio X-Forwarded-For; a Cloudflare acrescenta o IP real no fim.
        $this->withServerVariables(['REMOTE_ADDR' => '173.245.48.10'])
            ->withHeaders(['X-Forwarded-For' => '1.2.3.4, 200.150.10.20'])
            ->get('/_teste/ip')
            ->assertJsonPath('ip', '200.150.10.20');
    }
}
