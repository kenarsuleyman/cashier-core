<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cashier_invoices', function (Blueprint $table) {
            $table->id();
            // Assigned when the invoice is finalized; gapless per series and year.
            $table->string('number')->nullable()->unique();
            $table->morphs('billable');
            $table->foreignId('subscription_id')->nullable()->constrained()->nullOnDelete();
            $table->string('status');
            $table->string('billing_reason');
            // Makes a second invoice for the same subscription period impossible.
            $table->string('period_key')->nullable()->unique();
            $table->timestamp('period_start')->nullable();
            $table->timestamp('period_end')->nullable();
            $table->string('currency', 3);
            $table->bigInteger('subtotal')->default(0);
            $table->bigInteger('discount_total')->default(0);
            $table->bigInteger('tax_total')->default(0);
            $table->bigInteger('starting_balance')->default(0);
            $table->bigInteger('total')->default(0);
            $table->bigInteger('amount_due')->default(0);
            $table->bigInteger('amount_paid')->default(0);
            $table->unsignedSmallInteger('attempt_count')->default(0);
            $table->timestamp('next_payment_attempt_at')->nullable();
            $table->boolean('auto_collect')->default(true);
            $table->json('customer_snapshot')->nullable();
            $table->timestamp('finalized_at')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'next_payment_attempt_at']);
        });

        Schema::create('cashier_invoice_lines', function (Blueprint $table) {
            $table->id();
            $table->morphs('billable');
            $table->foreignId('subscription_id')->nullable()->constrained()->nullOnDelete();
            // null = pending line (proration or tab) waiting for the next invoice.
            $table->foreignId('invoice_id')->nullable()->constrained('cashier_invoices')->cascadeOnDelete();
            $table->foreignId('subscription_item_id')->nullable()->constrained()->nullOnDelete();
            $table->string('price')->nullable();
            $table->string('description');
            $table->unsignedInteger('quantity')->default(1);
            $table->bigInteger('unit_amount');
            $table->bigInteger('amount');
            $table->string('currency', 3);
            $table->boolean('proration')->default(false);
            $table->timestamp('period_start')->nullable();
            $table->timestamp('period_end')->nullable();
            $table->decimal('tax_rate', 5, 2)->nullable();
            $table->timestamps();

            $table->index(['subscription_id', 'invoice_id']);
        });

        Schema::create('cashier_invoice_sequences', function (Blueprint $table) {
            $table->string('series');
            $table->unsignedSmallInteger('year');
            $table->unsignedBigInteger('last_number')->default(0);

            $table->primary(['series', 'year']);
        });

        Schema::create('cashier_balance_transactions', function (Blueprint $table) {
            $table->id();
            $table->morphs('billable');
            $table->string('currency', 3);
            // Negative = credit owed to the customer (Stripe convention).
            $table->bigInteger('amount');
            $table->string('type');
            $table->foreignId('invoice_id')->nullable()->constrained('cashier_invoices')->nullOnDelete();
            $table->bigInteger('ending_balance');
            $table->string('description')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cashier_balance_transactions');
        Schema::dropIfExists('cashier_invoice_sequences');
        Schema::dropIfExists('cashier_invoice_lines');
        Schema::dropIfExists('cashier_invoices');
    }
};
