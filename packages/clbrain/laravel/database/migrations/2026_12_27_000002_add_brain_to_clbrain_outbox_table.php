<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** 0.2.1: which brain a row goes to, for apps that feed several brains. Null = the app's one brain. */
return new class extends Migration {
    public function getConnection(): ?string
    {
        return config('clbrain.connection');
    }

    public function up(): void
    {
        $schema = Schema::connection($this->getConnection());
        if (!$schema->hasTable('clbrain_outbox') || $schema->hasColumn('clbrain_outbox', 'brain')) {
            return;
        }
        $schema->table('clbrain_outbox', function (Blueprint $t) {
            $t->string('brain', 63)->nullable()->after('id');
            $t->index(['brain', 'status', 'next_at'], 'idx_clbrain_outbox_brain');
        });
    }

    public function down(): void
    {
        $schema = Schema::connection($this->getConnection());
        if ($schema->hasTable('clbrain_outbox') && $schema->hasColumn('clbrain_outbox', 'brain')) {
            $schema->table('clbrain_outbox', function (Blueprint $t) {
                $t->dropIndex('idx_clbrain_outbox_brain');
                $t->dropColumn('brain');
            });
        }
    }
};
