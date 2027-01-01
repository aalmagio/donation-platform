<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('donations', function (Blueprint $table) {
            $table->unsignedInteger('installment')->nullable()->comment('Numero della rata: 0 è quella pagata dal donatore');
            $table->date('retry_on')->nullable()->index()->comment('Quando ripetere una rata non riuscita');

            // Impedisce di creare due volte la stessa rata.
            $table->unique(['recurring_plan_id', 'installment']);
        });

        Schema::table('recurring_plans', function (Blueprint $table) {
            $table->string('paused_reason', 32)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('donations', function (Blueprint $table) {
            // La chiave esterna ha bisogno di un indice suo prima di togliere quello unico.
            $table->index('recurring_plan_id');
            $table->dropUnique(['recurring_plan_id', 'installment']);
            $table->dropIndex(['retry_on']);
            $table->dropColumn(['installment', 'retry_on']);
        });

        Schema::table('recurring_plans', fn (Blueprint $table) => $table->dropColumn('paused_reason'));
    }
};
