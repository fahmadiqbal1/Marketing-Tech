<?php

namespace App\Console\Commands;

use App\Models\McpServer;
use Illuminate\Console\Command;

/**
 * Registers OmniVoice-Studio's bundled MCP server in `mcp_servers` (platform
 * level — business_id NULL) so agents can drive audio generation through the
 * universal `mcp_tool` (see App\Services\McpToolService).
 *
 * OmniVoice's own docs/mcp.md documents two ways to connect:
 *   - Streamable HTTP: the mounted `{base_url}/mcp` endpoint (JSON-RPC posted
 *     directly to that URL — no `/tools/call` suffix).
 *   - stdio: a bundled shim (`python -m backend.mcp_shim`), intended to run
 *     from a local checkout of the OmniVoice-Studio repo (`cwd` = repo root).
 *
 * Neither matches this app's transports exactly:
 *   - McpToolService's 'http'/'sse' transport POSTs to "{url}/tools/call"
 *     (a simplified convention, not the raw MCP streamable-HTTP JSON-RPC
 *     OmniVoice actually speaks at `/mcp`) — using it here would silently
 *     hit the wrong path.
 *   - The stdio shim assumes a git checkout on the host, but this app
 *     deploys OmniVoice via Docker only (docker-compose.omnivoice.yml) —
 *     there's no host-side `OmniVoice-Studio/` directory to `cd` into.
 *
 * So this registers 'stdio' transport with `command` set to `docker exec`
 * INTO the running container, which does have the shim's code bundled
 * (the image "bundles the backend" per OmniVoice's docker install docs).
 * Per-client-id env vars are baked directly into the `docker exec -e ...`
 * command line (not left in `env_vars`) because `docker exec` does not
 * inherit the calling process's environment — Process::env() on our side
 * only sets env for the local `docker` CLI invocation, not the exec'd
 * process inside the container.
 *
 * Idempotent: safe to re-run (upserts by name + business_id).
 *
 *   php artisan media:register-mcp
 */
class RegisterMediaMcpCommand extends Command
{
    protected $signature   = 'media:register-mcp';
    protected $description = 'Register OmniVoice-Studio\'s MCP server in mcp_servers (OpenMontage has no MCP server — skipped)';

    /**
     * The exact stdio command the platform registers for OmniVoice. Single
     * source of truth: also how the cleanup migration recognises the one
     * operator-provisioned stdio row.
     */
    public static function shimCommand(): string
    {
        $containerName = 'marketing-omnivoice'; // must match docker-compose.omnivoice.yml container_name
        $port          = (string) parse_url(
            (string) config('media.omnivoice.base_url', 'http://127.0.0.1:3900'),
            PHP_URL_PORT
        ) ?: '3900';

        return sprintf(
            'docker exec -i -e OMNIVOICE_PORT=%s -e OMNIVOICE_CLIENT_ID=marketing-tech %s python -m backend.mcp_shim',
            escapeshellarg($port),
            escapeshellarg($containerName)
        );
    }

    public function handle(): int
    {
        $command = self::shimCommand();

        $server = McpServer::updateOrCreate(
            ['name' => 'omnivoice', 'business_id' => null],
            [
                'transport' => 'stdio',
                'command'   => $command,
                'url'       => null,
                'args'      => [],
                'env_vars'  => [], // baked into the command string — see docblock
                'is_active' => (bool) config('media.omnivoice.enabled', true),
                'capabilities' => [
                    'tools' => [
                        ['name' => 'generate_speech',     'description' => 'text -> WAV (base64), agent\'s bound voice unless profile_id passed'],
                        ['name' => 'transcribe',           'description' => 'base64 audio -> text (646 languages)'],
                        ['name' => 'list_voices',          'description' => 'enumerate available voice profiles'],
                        ['name' => 'list_personalities',   'description' => 'enumerate available personas'],
                        ['name' => 'list_languages',       'description' => 'enumerate supported languages'],
                        ['name' => 'check_health',         'description' => 'backend status + active device'],
                    ],
                ],
            ]
        );

        $this->info("Registered MCP server '{$server->name}' (id={$server->id}, transport=stdio).");
        $this->line("  command: {$command}");
        $this->newLine();
        $this->comment('OpenMontage has no MCP server documented — nothing registered for it. See docs/media-services.md.');

        return self::SUCCESS;
    }
}
