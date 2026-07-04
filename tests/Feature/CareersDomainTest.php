<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\JobPosting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Custom careers-domain (CNAME) routing: a request arriving on a business's
 * careers_domain Host is served that business's careers page at the domain root,
 * with no redirect (their domain stays in the address bar).
 */
class CareersDomainTest extends TestCase
{
    use RefreshDatabase;

    private function makeBusinessWithJob(string $domain): Business
    {
        $business = Business::factory()->create(['careers_domain' => $domain]);

        JobPosting::create([
            'business_id'     => $business->id,
            'title'           => 'Registered Nurse',
            'department'      => 'Clinical',
            'location'        => 'Faisalabad',
            'employment_type' => 'full_time',
            'level'           => 'mid',
            'description'     => 'Join our growing clinical team.',
            'status'          => 'active',
        ]);

        return $business;
    }

    public function test_careers_domain_host_serves_business_index_at_root(): void
    {
        $business = $this->makeBusinessWithJob('careers.example.test');

        $response = $this->get('http://careers.example.test/');

        $response->assertOk();
        $response->assertSee('Careers at ' . $business->name);
        $response->assertSee('Registered Nurse');
    }

    public function test_careers_domain_is_case_insensitive_and_ignores_www(): void
    {
        $this->makeBusinessWithJob('careers.example.test');

        $this->get('http://WWW.Careers.Example.Test/')
            ->assertOk()
            ->assertSee('Registered Nurse');
    }

    public function test_internal_prefix_is_not_reachable_on_the_main_host(): void
    {
        // Direct hit without the careers-domain rewrite → no tagged business → 404.
        $this->get('http://localhost/_careers-domain')->assertNotFound();
    }

    public function test_unknown_host_is_not_treated_as_a_careers_domain(): void
    {
        // A normal request on a non-careers host is unaffected (redirects to dashboard/login).
        $this->get('http://localhost/')->assertRedirect();
    }
}
