<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subscriptions', function (Blueprint $table) {
            $table->id();
            $table->morphs('billable');
            $table->string('type');
            $table->string('status');
            $table->string('gateway');
            // null = the billable's default card at charge time.
            $table->foreignId('payment_method_id')->nullable()->constrained('cashier_payment_methods')->nullOnDelete();
            $table->string('currency', 3);
            $table->string('interval');
            $table->unsignedSmallInteger('interval_count')->default(1);
            $table->timestamp('billing_cycle_anchor')->nullable();
            $table->timestamp('current_period_start')->nullable();
            $table->timestamp('current_period_end')->nullable();
            $table->timestamp('trial_ends_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->timestamp('paused_at')->nullable();
            $table->timestamp('resumes_at')->nullable();
            $table->timestamp('incomplete_expires_at')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['billable_type', 'billable_id', 'type']);
            $table->index(['status', 'current_period_end']);
        });

        Schema::create('subscription_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('subscription_id')->constrained()->cascadeOnDelete();
            $table->string('price');
            $table->string('product');
            $table->unsignedInteger('quantity')->default(1);
            // Price snapshot in minor units: existing subscribers keep their price until swapped.
            $table->bigInteger('unit_amount');
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->unique(['subscription_id', 'price']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subscription_items');
        Schema::dropIfExists('subscriptions');
    }
};
