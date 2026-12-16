<?php

use App\Console\Commands\RegisterMediaMcpCommand;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * stdio MCP servers run a shell command on our hosts, so tenants can no longer
 * register them. Rows a tenant created before that restriction would still
 * execute, and on this schema they are indistinguishable from operator rows by
 * business_id alone (nothing ever stamped it).
 *
 * The one legitimate stdio row is OmniVoice, registered by `media:register-mcp`.
 * Anything stdio that is not exactly that row is deactivated, not deleted, so it
 * stays inspectable. "Exactly that row" includes empty args and env_vars: an
 * environment such as DOCKER_HOST would redirect the command. If the OmniVoice
 * port changed since it was registered it is deactivated too (fails closed) —
 * re-run `php artisan media:register-mcp`.
 */
return new class extends Migration
{
    public function up(): void
    {
        $operatorCommand = RegisterMediaMcpCommand::shimCommand();

        // Few rows, so decide in PHP: portable across database drivers, and the
        // "exactly the operator row" rule reads as one condition.
        $isOperatorRow = fn (object $row): bool => $row->name === 'omnivoice'
            && $row->business_id === null
            && $row->command === $operatorCommand
            && json_decode((string) $row->args, true) === []
            && json_decode((string) $row->env_vars, true) === [];

        $ids = DB::table('mcp_servers')
            ->where('transport', 'stdio')
            ->get()
            ->reject($isOperatorRow)
            ->pluck('id')
            ->all();

        DB::table('mcp_servers')->whereIn('id', $ids)->update(['is_active' => false]);
    }

    public function down(): void
    {
        // Deliberately not reversed: re-enabling arbitrary stdio commands is the vulnerability.
    }
};
