<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cashier_coupons', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique();
            $table->string('name');
            $table->decimal('percent_off', 5, 2)->nullable();
            $table->bigInteger('amount_off')->nullable();
            $table->string('currency', 3)->nullable();
            // once | repeating | forever
            $table->string('duration')->default('once');
            // Number of invoices a "repeating" coupon applies to.
            $table->unsignedSmallInteger('duration_in_cycles')->nullable();
            $table->unsignedInteger('max_redemptions')->nullable();
            $table->unsignedInteger('times_redeemed')->default(0);
            $table->timestamp('redeem_by')->nullable();
            // Price ids the coupon is limited to (null = all).
            $table->json('applies_to')->nullable();
            $table->boolean('active')->default(true);
            $table->timestamps();
        });

        Schema::create('cashier_discounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('coupon_id')->constrained('cashier_coupons');
            $table->morphs('billable');
            // null = applies to all the customer's invoices.
            $table->foreignId('subscription_id')->nullable()->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('remaining_cycles')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->timestamps();
        });

        Schema::table('cashier_invoice_lines', function (Blueprint $table) {
            $table->bigInteger('discount_amount')->default(0)->after('amount');
        });
    }

    public function down(): void
    {
        Schema::table('cashier_invoice_lines', function (Blueprint $table) {
            $table->dropColumn('discount_amount');
        });

        Schema::dropIfExists('cashier_discounts');
        Schema::dropIfExists('cashier_coupons');
    }
};
