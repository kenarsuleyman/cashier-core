<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per billable and gateway. The auto-increment id doubles as an
        // integer customer number for gateways that need one (Sipay).
        Schema::create('cashier_customers', function (Blueprint $table) {
            $table->id();
            $table->morphs('billable');
            $table->string('gateway');
            // Gateway customer reference (iyzico cardUserKey, Sipay customer_number).
            $table->string('reference')->nullable();
            $table->timestamps();

            $table->unique(['billable_type', 'billable_id', 'gateway']);
            $table->index(['gateway', 'reference']);
        });

        Schema::create('cashier_payment_methods', function (Blueprint $table) {
            $table->id();
            $table->morphs('billable');
            $table->foreignId('customer_id')->constrained('cashier_customers');
            $table->string('gateway');
            $table->string('token');
            $table->string('brand')->nullable();
            $table->string('type')->nullable();
            $table->string('last_four', 4)->nullable();
            $table->unsignedTinyInteger('exp_month')->nullable();
            $table->unsignedSmallInteger('exp_year')->nullable();
            $table->string('bin', 8)->nullable();
            $table->string('bank')->nullable();
            $table->string('alias')->nullable();
            $table->boolean('is_default')->default(false);
            $table->timestamps();
            $table->softDeletes();

            $table->index(['gateway', 'token']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cashier_payment_methods');
        Schema::dropIfExists('cashier_customers');
    }
};
