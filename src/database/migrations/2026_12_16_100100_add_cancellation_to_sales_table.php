<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales', function (Blueprint $table) {
            $table->timestamp('canceled_at')->nullable()->after('confirmed_at');
            $table->foreignId('canceled_by_user_id')->nullable()->after('canceled_at')->constrained('users')->nullOnDelete();
            $table->string('cancel_reason', 500)->nullable()->after('canceled_by_user_id');
        });
    }

    public function down(): void
    {
        Schema::table('sales', function (Blueprint $table) {
            $table->dropConstrainedForeignId('canceled_by_user_id');
            $table->dropColumn(['canceled_at', 'cancel_reason']);
        });
    }
};
