<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Same columns as clbrain/php schema/*.sql. Times are UTC 'Y-m-d H:i:s' strings. */
return new class extends Migration {
    public function getConnection(): ?string
    {
        return config('clbrain.connection');
    }

    public function up(): void
    {
        $schema = Schema::connection($this->getConnection());
        if ($schema->hasTable('clbrain_outbox')) {
            // an app that ran clbrain/php's SQL by hand already has it; 0.2.1 adds `brain`
            if (!$schema->hasColumn('clbrain_outbox', 'brain')) {
                $schema->table('clbrain_outbox', fn (Blueprint $t) => $t->string('brain', 64)->nullable()->after('id'));
            }

            return;
        }
        Schema::connection($this->getConnection())->create('clbrain_outbox', function (Blueprint $t) {
            $t->id();
            $t->string('brain', 64)->nullable(); // 0.2.1: which brain, when one table feeds several
            $t->string('external_id', 200)->unique();
            $t->mediumText('body');
            $t->string('status', 10)->default('pending');
            $t->unsignedInteger('attempts')->default(0);
            $t->dateTime('next_at');
            $t->string('last_error', 500)->nullable();
            $t->dateTime('created_at');
            $t->dateTime('sent_at')->nullable();
            $t->index(['status', 'next_at'], 'idx_clbrain_outbox_due');
        });
    }

    public function down(): void
    {
        Schema::connection($this->getConnection())->dropIfExists('clbrain_outbox');
    }
};
