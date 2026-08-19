<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Gate 1 (tenant execution envelope), G1-6 — mcp_servers.business_id has
 * existed (nullable, indexed) since the table was created, but nothing ever
 * read or wrote it: DashboardController::apiMcpServers()/apiMcpServerCreate()
 * ignored it entirely (every server listed to every tenant, every new server
 * created ownerless) and McpToolService::resolveServer() matched by `name`
 * alone with zero tenant filtering — any agent job, regardless of business,
 * could resolve and execute against any other tenant's registered MCP server
 * (stdio command + env_vars, or an HTTP endpoint + arbitrary params).
 *
 * NULL business_id is kept as an intentional value, not backfilled — it's
 * the "platform-wide, available to every tenant" case (e.g. the OmniVoice
 * MCP server registered by `media:register-mcp` with business_id explicitly
 * null). Only a real FK is added here; the application-layer fix (own-or-null
 * scoping in the controller and the tool-execution service) ships alongside
 * this migration in the same commit.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(
            "ALTER TABLE mcp_servers ADD CONSTRAINT mcp_servers_business_id_fk "
            . "FOREIGN KEY (business_id) REFERENCES businesses(id) ON DELETE CASCADE"
        );
    }

    public function down(): void
    {
        DB::statement("ALTER TABLE mcp_servers DROP CONSTRAINT IF EXISTS mcp_servers_business_id_fk");
    }
};
