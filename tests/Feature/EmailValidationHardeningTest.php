<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * GHSA-5vg9-5847-vvmq — "CRLF injection in default email rule" (high).
 *
 * Affects Laravel <12.60.0. This app is on 11.x, where no patched release
 * exists, so the mitigation is the framework's own stricter validator:
 * `email:rfc,strict` rejects the quoted-local-part CRLF payload that the
 * default `email` rule accepts.
 *
 * Verified empirically before applying (v11.56.0):
 *   default        "a\r\nBcc: x@y.com"@b.com  -> PASSES
 *   email:rfc,strict                          -> rejected
 *
 * This test pins that mitigation so a future refactor cannot quietly drop
 * `:rfc,strict` back to a bare `email` rule on a public, mail-sending path.
 */
class EmailValidationHardeningTest extends TestCase
{
    use RefreshDatabase;

    /** The exact advisory vector: CRLF smuggled inside a quoted local part. */
    private const CRLF_PAYLOAD = "\"a\r\nBcc: attacker@evil.com\"@example.com";

    public function test_the_default_email_rule_really_is_vulnerable_to_this_payload(): void
    {
        // Establishes the mitigation is load-bearing rather than decorative.
        // If a future framework upgrade fixes the default rule, this test
        // flips and tells us the :rfc,strict workaround can be reconsidered.
        $this->assertTrue(
            validator(['e' => self::CRLF_PAYLOAD], ['e' => 'required|email'])->passes(),
            'Default email rule no longer accepts the CRLF payload — re-evaluate whether :rfc,strict is still needed.'
        );
    }

    public function test_strict_rule_rejects_the_crlf_payload(): void
    {
        $this->assertFalse(
            validator(['e' => self::CRLF_PAYLOAD], ['e' => 'required|email:rfc,strict'])->passes()
        );
    }

    public function test_password_reset_rejects_a_crlf_bearing_address(): void
    {
        // The highest-risk public path: unauthenticated AND it sends mail.
        $this->post('/forgot-password', ['email' => self::CRLF_PAYLOAD])
            ->assertSessionHasErrors('email');
    }

    public function test_public_careers_application_rejects_a_crlf_bearing_address(): void
    {
        $business = \App\Models\Business::factory()->create();
        $job      = \App\Models\JobPosting::create([
            'business_id'     => $business->id,
            'title'           => 'Nurse',
            'department'      => 'Clinical',
            'location'        => 'Faisalabad',
            'employment_type' => 'full_time',
            'level'           => 'mid',
            'description'     => 'A role.',
            'status'          => 'active',
        ]);

        $this->post("/careers/{$business->slug}/{$job->id}/apply", [
            'name'  => 'Test Applicant',
            'email' => self::CRLF_PAYLOAD,
            'cv_text' => 'Experienced nurse.',
        ])->assertSessionHasErrors('email');
    }

    public function test_a_legitimate_address_still_passes_every_hardened_path(): void
    {
        // The mitigation must not break real users.
        $this->assertTrue(
            validator(['e' => 'real.person+tag@example.co.uk'], ['e' => 'required|email:rfc,strict'])->passes()
        );
    }
}
