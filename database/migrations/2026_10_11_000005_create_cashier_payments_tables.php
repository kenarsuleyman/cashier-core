<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Write-ahead ledger: a row is committed before every gateway call, so a
        // charge whose outcome is unknown can be reconciled instead of re-sent.
        Schema::create('cashier_payments', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->nullableMorphs('billable');
            $table->foreignId('subscription_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('invoice_id')->nullable()->constrained('cashier_invoices')->nullOnDelete();
            $table->foreignId('payment_method_id')->nullable()->constrained('cashier_payment_methods')->nullOnDelete();
            $table->string('gateway');
            $table->string('gateway_payment_id')->nullable()->index();
            $table->string('idempotency_key')->unique();
            $table->bigInteger('amount');
            $table->bigInteger('refunded_amount')->default(0);
            $table->string('currency', 3);
            $table->string('status');
            $table->unsignedSmallInteger('attempt')->default(1);
            $table->boolean('off_session')->default(false);
            $table->boolean('save_card')->default(false);
            $table->string('decline_type')->nullable();
            $table->string('failure_code')->nullable();
            $table->text('failure_message')->nullable();
            // Matches the gateway callback (checkout token, conversation id...).
            $table->string('gateway_reference')->nullable()->index();
            $table->string('description')->nullable();
            $table->text('success_url')->nullable();
            $table->text('cancel_url')->nullable();
            $table->json('customer_snapshot')->nullable();
            $table->json('metadata')->nullable();
            $table->json('raw')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'updated_at']);
        });

        Schema::create('cashier_refunds', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('payment_id')->constrained('cashier_payments')->cascadeOnDelete();
            $table->string('gateway_refund_id')->nullable();
            $table->bigInteger('amount');
            $table->string('currency', 3);
            $table->string('idempotency_key')->unique();
            $table->string('status');
            $table->string('reason')->nullable();
            $table->text('failure_message')->nullable();
            $table->json('raw')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cashier_refunds');
        Schema::dropIfExists('cashier_payments');
    }
};
