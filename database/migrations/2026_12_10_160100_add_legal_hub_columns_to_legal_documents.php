<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LegalHub writes document_name, reference_id, form_data, price and
 * is_stamped, but the original table never had those columns, so
 * draft creation could not work end to end (P1-28). Add what is
 * missing without touching existing data.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('legal_documents')) {
            return;
        }

        Schema::table('legal_documents', function (Blueprint $table) {
            if (!Schema::hasColumn('legal_documents', 'document_name')) {
                $table->string('document_name')->nullable();
            }
            if (!Schema::hasColumn('legal_documents', 'reference_id')) {
                $table->string('reference_id')->nullable()->index();
            }
            if (!Schema::hasColumn('legal_documents', 'form_data')) {
                $table->json('form_data')->nullable();
            }
            if (!Schema::hasColumn('legal_documents', 'price')) {
                $table->decimal('price', 15, 2)->default(0);
            }
            if (!Schema::hasColumn('legal_documents', 'is_stamped')) {
                $table->boolean('is_stamped')->default(false);
            }
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('legal_documents')) {
            return;
        }

        Schema::table('legal_documents', function (Blueprint $table) {
            foreach (['document_name', 'reference_id', 'form_data', 'price', 'is_stamped'] as $column) {
                if (Schema::hasColumn('legal_documents', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
