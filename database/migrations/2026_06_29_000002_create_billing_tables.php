<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Plan catalogue — purchasable tiers with per-tier limits in `features`.
        Schema::create('plans', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('slug')->unique();
            $table->string('name');
            $table->text('description')->nullable();
            $table->integer('price_cents')->default(0);
            $table->string('currency', 3)->default('usd');
            $table->string('interval')->default('month'); // month | year
            $table->string('stripe_price_id')->nullable();
            $table->integer('trial_days')->default(0);
            $table->jsonb('features')->default('{}'); // limits + feature flags
            $table->boolean('is_active')->default(true);
            $table->integer('sort_order')->default(0);
            $table->timestamps();
        });

        // One row per business per Stripe subscription lifecycle.
        Schema::create('subscriptions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('business_id')->index();
            $table->uuid('plan_id')->nullable();
            $table->string('status')->default('incomplete'); // trialing|active|past_due|canceled|incomplete|unpaid
            $table->string('stripe_subscription_id')->nullable()->index();
            $table->string('stripe_price_id')->nullable();
            $table->timestamp('current_period_end')->nullable();
            $table->timestamp('trial_ends_at')->nullable();
            $table->boolean('cancel_at_period_end')->default(false);
            $table->timestamp('canceled_at')->nullable();
            $table->timestamp('ends_at')->nullable(); // grace-period end
            $table->timestamps();
        });

        // Billing identity + app-level signup trial on the tenant.
        Schema::table('businesses', function (Blueprint $table) {
            if (! Schema::hasColumn('businesses', 'stripe_customer_id')) {
                $table->string('stripe_customer_id')->nullable()->index()->after('is_active');
            }
            if (! Schema::hasColumn('businesses', 'trial_ends_at')) {
                $table->timestamp('trial_ends_at')->nullable()->after('stripe_customer_id');
            }
        });
    }

    public function down(): void
    {
        Schema::table('businesses', function (Blueprint $table) {
            foreach (['stripe_customer_id', 'trial_ends_at'] as $col) {
                if (Schema::hasColumn('businesses', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
        Schema::dropIfExists('subscriptions');
        Schema::dropIfExists('plans');
    }
};
