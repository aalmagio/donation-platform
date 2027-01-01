<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('refunds', function (Blueprint $table) {
            $table->string('crm_status', 16)->nullable()->index()->comment('Vuoto = niente da inviare');
            $table->string('crm_error')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('refunds', function (Blueprint $table) {
            $table->dropIndex(['crm_status']);
        });
        Schema::table('refunds', function (Blueprint $table) {
            $table->dropColumn(['crm_status', 'crm_error']);
        });
    }
};
