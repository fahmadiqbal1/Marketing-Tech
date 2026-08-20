<?php

namespace Tests\Unit;

use App\Agents\ContentAgent;
use Tests\TestCase;

/**
 * Gate 5, G5-5/ADR-0005 decisions 6+7: platform hashtag/char limits used to
 * be duplicated across config/agents.php's prose, AgentSkillsSeeder's
 * manifest, and THREE separate hardcoded tables inside ContentAgent — all
 * independently drifted (Twitter hashtags: config said 1-2, everywhere else
 * said 2-3; Facebook: "3-5" in one ContentAgent table vs "no more than 3" in
 * another). Now one canonical config('agents.platform_content_rules')
 * source, with a code-level cap ContentAgent::enforceHashtagCap() actually
 * enforces rather than trusting the LLM to self-count from prose.
 *
 * Tests reflection-call the private helpers directly — they're small, pure
 * logic with no AI/HTTP dependency, and the tool methods that use them
 * require full LLM response mocking to exercise otherwise.
 */
class PlatformContentRulesTest extends TestCase
{
    private function agent(): ContentAgent
    {
        return app(ContentAgent::class);
    }

    private function callPrivate(object $obj, string $method, array $args = []): mixed
    {
        $ref = new \ReflectionMethod($obj, $method);
        $ref->setAccessible(true);
        return $ref->invokeArgs($obj, $args);
    }

    public function test_platform_rule_returns_the_canonical_config_values(): void
    {
        $rule = $this->callPrivate($this->agent(), 'platformRule', ['instagram']);

        $this->assertSame(config('agents.platform_content_rules.instagram'), $rule);
        $this->assertSame(5, $rule['hashtags_min']);
        $this->assertSame(10, $rule['hashtags_max']);
    }

    public function test_platform_rule_falls_back_for_an_unknown_platform(): void
    {
        $rule = $this->callPrivate($this->agent(), 'platformRule', ['myspace']);

        $this->assertArrayHasKey('hashtag_cap', $rule);
    }

    public function test_enforce_hashtag_cap_truncates_to_the_platform_max(): void
    {
        $tags = ['#a', '#b', '#c', '#d', '#e', '#f', '#g', '#h', '#i', '#j', '#k', '#l'];

        $capped = $this->callPrivate($this->agent(), 'enforceHashtagCap', [$tags, 'twitter']);

        $this->assertCount(3, $capped, 'Twitter caps at 3 (config agents.platform_content_rules.twitter.hashtag_cap)');
        $this->assertSame(['#a', '#b', '#c'], $capped);
    }

    public function test_enforce_hashtag_cap_leaves_a_compliant_list_untouched(): void
    {
        $tags = ['#a', '#b'];

        $capped = $this->callPrivate($this->agent(), 'enforceHashtagCap', [$tags, 'twitter']);

        $this->assertSame($tags, $capped);
    }

    // ── Config self-consistency (regression guard against future drift) ──

    public function test_config_prose_platform_standards_matches_canonical_hashtag_counts(): void
    {
        // The "## Platform Standards" block lives in the content agent's
        // system_prompt (config('agents.agents.content.system_prompt')).
        $prose = config('agents.agents.content.system_prompt', '');
        $rules = config('agents.platform_content_rules');

        // The static prose block (config/agents.php's "## Platform Standards"
        // section) is hand-maintained, not string-interpolated from the
        // canonical array — this guards that the two haven't drifted again.
        // Only asserts on platforms the prose actually mentions by name.
        foreach (['twitter' => 'Twitter', 'linkedin' => 'LinkedIn', 'instagram' => 'Instagram'] as $key => $label) {
            if (! str_contains($prose, $label)) {
                continue;
            }
            $expected = "{$rules[$key]['hashtags_min']}-{$rules[$key]['hashtags_max']} hashtags";
            $this->assertStringContainsString(
                $expected,
                $prose,
                "Platform Standards prose for {$label} has drifted from platform_content_rules (expected '{$expected}')"
            );
        }
    }
}
