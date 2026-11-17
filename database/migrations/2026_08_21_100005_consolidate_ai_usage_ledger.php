<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('ai_usage')) {
            return;
        }

        DB::statement(<<<'SQL'
            INSERT INTO ai_requests (
                id, business_id, provider, model, request_type, tokens_in,
                tokens_out, cost_usd, status, request_metadata, requested_at
            )
            SELECT
                gen_random_uuid(), business_id, provider, COALESCE(model, 'unknown'),
                LEFT(COALESCE(feature, CASE WHEN image_count > 0 THEN 'image' ELSE 'chat' END), 50),
                input_tokens, output_tokens, cost_usd, 'success',
                jsonb_build_object('migrated_from', 'ai_usage', 'legacy_id', id, 'image_count', image_count),
                created_at
            FROM ai_usage
        SQL);

        Schema::drop('ai_usage');
    }

    public function down(): void
    {
        Schema::create('ai_usage', function (Blueprint $table): void {
            $table->id();
            $table->uuid('business_id')->nullable()->index();
            $table->string('provider', 32);
            $table->string('model', 64)->nullable();
            $table->string('feature', 64)->nullable();
            $table->unsignedInteger('input_tokens')->default(0);
            $table->unsignedInteger('output_tokens')->default(0);
            $table->unsignedSmallInteger('image_count')->default(0);
            $table->decimal('cost_usd', 10, 6)->default(0);
            $table->json('metadata')->nullable();
            $table->timestamp('created_at')->index();
            $table->index(['business_id', 'created_at']);
        });

        DB::statement(<<<'SQL'
            INSERT INTO ai_usage (
                id, business_id, provider, model, feature, input_tokens,
                output_tokens, image_count, cost_usd, metadata, created_at
            )
            SELECT
                (request_metadata->>'legacy_id')::bigint, business_id, provider, model,
                request_type, tokens_in, tokens_out,
                COALESCE((request_metadata->>'image_count')::integer, 0), cost_usd,
                NULL, requested_at
            FROM ai_requests
            WHERE request_metadata->>'migrated_from' = 'ai_usage'
        SQL);

        DB::table('ai_requests')
            ->whereRaw("request_metadata->>'migrated_from' = 'ai_usage'")
            ->delete();
    }
};
