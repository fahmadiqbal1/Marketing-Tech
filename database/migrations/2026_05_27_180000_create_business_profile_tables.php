<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Business Awareness module — three tables.
 *
 *   business_profiles      One row per business. Rich JSON dimensions + confidence score.
 *   business_questions     Open question queue. Each answer raises confidence in one dimension.
 *   business_media_assets  Photos/videos owner has shared, with AI descriptions and tags.
 *
 * Tenant isolation: BusinessScope on the Eloquent models, plus DB-level FK to businesses.
 * Generic agent skills live in the existing knowledge_base table (separate from this).
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('business_profiles', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('business_id');

            // Dimension JSON columns — each holds structured profile data for that area
            $t->json('identity')->nullable();           // {legal_name, tagline, founding_year, usp, founders}
            $t->json('services')->nullable();           // [{name, description, price, duration, target_audience}]
            $t->json('team')->nullable();               // [{name, role, qualifications, photo_storage_key, specialties}]
            $t->json('brand_voice')->nullable();        // {tone, formality, dos, donts, sample_sentences}
            $t->json('visual_identity')->nullable();    // {palette, logo_url, photography_style, sample_image_keys}
            $t->json('target_audience')->nullable();    // {demographics, pain_points, languages, channels}
            $t->json('location_hours')->nullable();     // {address, hours_by_day, holidays, parking, languages_spoken}
            $t->json('competitors')->nullable();        // [{name, what_they_do, how_we_differ}]
            $t->json('compliance')->nullable();         // {regulatory_body, license_numbers, forbidden_claims}
            $t->json('content_inspiration')->nullable();// {past_winners, accounts_admired, formats_to_avoid}

            // Confidence tracking
            $t->json('confidence_by_dimension')->nullable(); // {identity: 95, services: 80, ...}
            $t->unsignedTinyInteger('overall_confidence')->default(0); // 0-100, weighted average
            $t->timestamp('last_assessed_at')->nullable();
            $t->json('assessment_metadata')->nullable(); // {last_claude_model, ...}

            $t->timestamps();

            $t->foreign('business_id')->references('id')->on('businesses')->cascadeOnDelete();
            $t->unique('business_id'); // 1:1
            $t->index('overall_confidence');
            $t->index('last_assessed_at');
        });

        Schema::create('business_questions', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('business_id');

            $t->string('dimension', 50);  // matches the column names in business_profiles
            $t->text('question');
            $t->text('why_we_ask')->nullable(); // rationale shown to owner (transparency)
            $t->unsignedTinyInteger('priority')->default(50); // 0-100, ordering hint
            $t->unsignedTinyInteger('confidence_gain_estimate')->default(10); // expected points

            $t->text('answer')->nullable();
            $t->json('media_attachments')->nullable(); // [{storage_key, type, ai_description}]
            $t->timestamp('asked_at')->nullable();
            $t->timestamp('answered_at')->nullable();
            $t->string('source', 20)->default('auto_generated'); // auto_generated|telegram|dashboard
            $t->bigInteger('telegram_message_id')->nullable(); // links to the TG message that asked it

            $t->timestamps();

            $t->foreign('business_id')->references('id')->on('businesses')->cascadeOnDelete();
            $t->index(['business_id', 'answered_at']);
            $t->index(['business_id', 'priority']);
            $t->index(['business_id', 'dimension']);
        });

        Schema::create('business_media_assets', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('business_id');

            $t->string('storage_key');
            $t->enum('media_type', ['image', 'video', 'audio']);
            $t->enum('source', ['telegram', 'dashboard_upload', 'scraped'])->default('telegram');
            $t->text('owner_caption')->nullable();       // raw text the owner sent alongside
            $t->text('ai_description')->nullable();      // Claude Vision narrative
            $t->json('extracted_facts')->nullable();     // {is_team_photo, is_clinic_interior, ...}
            $t->json('tags')->nullable();                // ["reception", "x-ray-room"] — for retrieval
            $t->string('linked_dimension', 50)->nullable(); // auto-routed dimension or null
            $t->uuid('linked_question_id')->nullable();  // if uploaded in response to a question
            $t->unsignedBigInteger('file_size_bytes')->nullable();
            $t->json('metadata')->nullable();            // dimensions, duration, format-specific
            $t->timestamps();

            $t->foreign('business_id')->references('id')->on('businesses')->cascadeOnDelete();
            $t->foreign('linked_question_id')->references('id')->on('business_questions')->nullOnDelete();
            $t->index(['business_id', 'media_type']);
            $t->index(['business_id', 'linked_dimension']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('business_media_assets');
        Schema::dropIfExists('business_questions');
        Schema::dropIfExists('business_profiles');
    }
};
