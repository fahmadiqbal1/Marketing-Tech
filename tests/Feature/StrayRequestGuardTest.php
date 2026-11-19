<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

/**
 * Proves tests/TestCase.php blocks unfaked HTTP. The probe is loopback on a
 * normally closed port, so with the guard removed it fails to connect locally,
 * unless an HTTP(S)_PROXY without a NO_PROXY entry for 127.0.0.1 routes it out.
 */
class StrayRequestGuardTest extends TestCase
{
    public function test_unfaked_request_throws(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('without a matching fake');

        Http::get('http://127.0.0.1:1/stray-request-guard-probe');
    }

    public function test_guard_is_active(): void
    {
        $this->assertTrue(Http::preventingStrayRequests());
    }

    public function test_fake_allows_only_matching_requests(): void
    {
        Http::fake(['allowed.test/*' => Http::response(['ok' => true])]);

        $this->assertTrue(Http::get('http://allowed.test/x')->json('ok'));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('without a matching fake');

        Http::get('http://127.0.0.1:1/x');
    }
}
