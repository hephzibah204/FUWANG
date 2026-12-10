<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('insurance_policies')) {
            return;
        }

        Schema::create('insurance_policies', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->index();
            $table->string('reference')->unique();
            $table->string('plate_number')->index();
            $table->string('insured_name');
            $table->string('variation_code')->nullable();
            $table->decimal('amount', 15, 2)->default(0);
            // Evidence the cover is real (P1-29). At least one of
            // these must be present before a purchase is a success.
            $table->text('certificate_url')->nullable();
            $table->string('policy_number')->nullable()->index();
            $table->string('status')->default('active')->index();
            $table->json('provider_response')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('insurance_policies');
    }
};
