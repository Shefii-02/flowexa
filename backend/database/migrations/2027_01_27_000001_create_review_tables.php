<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Customer reviews after a lead is enrolled: the admin's form (versioned), one unique one-time link per request, and the answers. */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('review_forms', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->index();
            $t->unsignedInteger('version');
            $t->json('questions');
            $t->text('message_template');
            $t->unsignedSmallInteger('expiry_days')->default(14);
            $t->boolean('is_active')->default(true);
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
            $t->unique(['company_id', 'version']);
        });

        Schema::create('review_requests', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->index();
            $t->unsignedBigInteger('lead_id')->index();
            $t->string('token', 40)->unique();
            $t->unsignedBigInteger('review_form_id')->nullable();
            $t->json('questions');                                   // snapshot: later edits to the form never change this link
            $t->string('customer_name', 150)->nullable();
            $t->string('customer_phone', 30)->nullable();
            $t->string('course', 200)->nullable();
            $t->unsignedBigInteger('primary_staff_id')->nullable()->index();
            $t->json('staff_ids')->nullable();
            $t->string('status', 12)->default('sent')->index();     // sent | opened | submitted | expired
            $t->timestamp('opened_at')->nullable();
            $t->timestamp('submitted_at')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
        });

        Schema::create('review_answers', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('review_request_id')->unique();
            $t->unsignedBigInteger('company_id')->index();
            $t->json('answers');
            $t->decimal('overall_rating', 3, 2)->nullable();
            $t->text('comment')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('review_answers');
        Schema::dropIfExists('review_requests');
        Schema::dropIfExists('review_forms');
    }
};
