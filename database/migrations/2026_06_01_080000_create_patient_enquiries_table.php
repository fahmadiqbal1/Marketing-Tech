<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Patient enquiries — the data layer behind the Catchment Map.
 *
 * One row per enquiry the clinic receives from any channel (Telegram, WhatsApp,
 * walk-in, social DM, website form, manual log). Carries enough free-text
 * location to geocode to a neighbourhood centroid so the map can plot real
 * demand without exposing exact addresses.
 *
 * Tenant-scoped: business_id (Aviva for now; multi-tenant ready). Soft-deleted.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('patient_enquiries', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('business_id');

            // Channel + raw identifiers (anonymous when no name given)
            $t->string('source', 24);                   // telegram | whatsapp | instagram | facebook | walk_in | website | call | other
            $t->string('source_ref', 80)->nullable();   // chat id / username / form id
            $t->string('name', 120)->nullable();
            $t->string('phone', 40)->nullable();

            // Location: what the patient SAID + what we resolved it to
            $t->string('raw_location', 200)->nullable();
            $t->string('normalized_location', 240)->nullable();
            $t->string('neighborhood', 120)->nullable();
            $t->string('city', 80)->default('Faisalabad');
            $t->string('country', 80)->default('Pakistan');
            $t->decimal('lat', 10, 7)->nullable();
            $t->decimal('lng', 10, 7)->nullable();
            $t->string('geocode_provider', 24)->nullable();
            $t->string('geocode_precision', 24)->nullable(); // city | neighborhood | street | point
            $t->timestamp('geocoded_at')->nullable();

            // Funnel: what they're interested in + where they are in the journey
            $t->string('interest', 80)->nullable();     // dental | lab | hydrafacial | gp | ...
            $t->string('status', 24)->default('new');   // new | contacted | booked | visited | converted | lost
            $t->text('notes')->nullable();

            $t->timestamps();
            $t->softDeletes();

            $t->index(['business_id', 'status']);
            $t->index(['business_id', 'source']);
            $t->index(['business_id', 'created_at']);
            $t->index(['business_id', 'neighborhood']);
            $t->index(['business_id', 'lat', 'lng']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('patient_enquiries');
    }
};
