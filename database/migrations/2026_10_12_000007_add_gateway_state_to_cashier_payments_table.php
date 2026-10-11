<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cashier_payments', function (Blueprint $table) {
            // Driver-private state of an on-session payment (PendingAction::$state).
            $table->json('gateway_state')->nullable()->after('gateway_reference');
        });
    }

    public function down(): void
    {
        Schema::table('cashier_payments', function (Blueprint $table) {
            $table->dropColumn('gateway_state');
        });
    }
};
