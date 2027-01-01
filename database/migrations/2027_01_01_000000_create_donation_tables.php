<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Tutti gli importi sono in centesimi.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('campaigns', function (Blueprint $table) {
            $table->id();
            $table->string('slug')->unique();
            $table->string('name');
            $table->boolean('active')->default(true);
            $table->json('amounts')->comment('Per frequenza: importo minimo e importi suggeriti');
            $table->json('allowed_origins')->nullable()->comment('Siti su cui il donatore può tornare');
            $table->json('crm_codes')->nullable()->comment('Codici della campagna nel CRM');
            $table->timestamps();
        });

        Schema::create('donors', function (Blueprint $table) {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->string('type', 16)->default('person')->comment('person | company');
            $table->string('first_name', 100)->nullable();
            $table->string('last_name', 100)->nullable();
            $table->string('company_name')->nullable();
            $table->string('email')->index();
            $table->string('phone', 32)->nullable();
            $table->string('tax_code', 32)->nullable()->comment('Codice fiscale');
            $table->string('vat_number', 32)->nullable();
            $table->date('birth_date')->nullable();
            $table->string('address')->nullable();
            $table->string('postal_code', 16)->nullable();
            $table->string('city', 100)->nullable();
            $table->string('province', 100)->nullable();
            $table->char('country', 2)->default('IT');
            $table->string('locale', 5)->default('it');
            $table->timestamps();
        });

        Schema::create('consents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('donor_id')->constrained()->cascadeOnDelete();
            $table->string('purpose', 32);
            $table->boolean('granted');
            $table->string('policy_version', 32);
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('recurring_plans', function (Blueprint $table) {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('donor_id')->constrained()->restrictOnDelete();
            $table->foreignId('campaign_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('amount');
            $table->char('currency', 3);
            $table->string('frequency', 16);
            $table->string('status', 16);
            $table->string('method', 16);
            $table->string('gateway', 32);
            $table->text('token')->nullable()->comment('Cifrato');
            $table->date('token_expires_at')->nullable();
            $table->date('started_on')->nullable();
            $table->date('next_charge_on')->nullable();
            $table->timestamps();

            $table->index(['status', 'next_charge_on']);
        });

        Schema::create('donations', function (Blueprint $table) {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('donor_id')->constrained()->restrictOnDelete();
            $table->foreignId('campaign_id')->constrained()->restrictOnDelete();
            $table->foreignId('recurring_plan_id')->nullable()->constrained()->restrictOnDelete();
            $table->unsignedInteger('amount');
            $table->char('currency', 3);
            $table->string('status', 16)->index();
            $table->string('note', 500)->nullable();
            $table->text('return_url')->nullable();
            $table->string('idempotency_key', 64)->nullable();
            $table->char('request_hash', 64)->nullable();
            $table->timestamp('paid_at')->nullable()->index();
            $table->timestamps();

            $table->unique(['campaign_id', 'idempotency_key']);
        });

        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('donation_id')->constrained()->restrictOnDelete();
            $table->string('method', 16);
            $table->string('gateway', 32);
            $table->string('reference')->nullable()->comment('Identificativo presso il gateway');
            $table->string('status', 16)->index();
            $table->unsignedInteger('amount');
            $table->char('currency', 3);
            $table->string('error')->nullable();
            $table->text('redirect_url')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();

            $table->unique(['gateway', 'reference']);
        });

        Schema::create('crm_syncs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('donation_id')->constrained()->cascadeOnDelete();
            $table->string('crm', 32);
            $table->string('status', 16)->index();
            $table->string('external_donor_id')->nullable();
            $table->string('external_donation_id')->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->text('last_error')->nullable();
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();

            $table->unique(['donation_id', 'crm']);
        });
    }

    public function down(): void
    {
        foreach (['crm_syncs', 'payments', 'donations', 'recurring_plans', 'consents', 'donors', 'campaigns'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
