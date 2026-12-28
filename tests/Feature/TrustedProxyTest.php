<?php

namespace Tests\Feature;

use Tests\TestCase;

class TrustedProxyTest extends TestCase
{
    private function hstsFor(string $proxies): ?string
    {
        config(['trustedproxy.proxies' => $proxies]);

        return $this->get('/up', ['X-Forwarded-Proto' => 'https'])->headers->get('Strict-Transport-Security');
    }

    public function test_no_proxy_is_trusted_unless_configured(): void
    {
        $this->assertArrayHasKey('proxies', (array) config('trustedproxy'));
        $this->assertNull(config('trustedproxy.proxies'));
        $this->assertNull($this->hstsFor(''));
    }

    public function test_a_configured_proxy_can_report_https(): void
    {
        $this->assertNotNull($this->hstsFor('127.0.0.1'));
    }

    public function test_an_unlisted_proxy_is_ignored(): void
    {
        $this->assertNull($this->hstsFor('10.9.9.9'));
    }
}
