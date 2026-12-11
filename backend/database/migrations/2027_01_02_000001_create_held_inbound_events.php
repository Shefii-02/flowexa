<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Inbound events (WhatsApp / Instagram messages, Meta lead-form leads) that arrived while a company's plan had ended — kept so they are processed when it renews. */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('held_inbound_events', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->index();
            $t->string('channel', 20);                       // wa_cloud | instagram | wa_chat | meta_lead
            $t->json('payload');
            $t->string('status', 12)->default('pending');    // pending | replayed | expired | failed
            $t->timestamp('received_at')->useCurrent();
            $t->timestamp('replayed_at')->nullable();
            $t->string('error', 255)->nullable();
            $t->index(['status', 'company_id']);
        });
    }

    public function down(): void { Schema::dropIfExists('held_inbound_events'); }
};
