<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** clbrain/laravel 0.3.0: settings the CLBrain Platform tab sends (setup call), kept in the app's database. */
return new class extends Migration
{
    public function getConnection(): ?string
    {
        return config('clbrain.connection');
    }

    public function up(): void
    {
        if (Schema::connection($this->getConnection())->hasTable('clbrain_settings')) {
            return;
        }
        Schema::connection($this->getConnection())->create('clbrain_settings', function (Blueprint $t) {
            $t->string('key', 64)->primary();
            $t->text('value');
            $t->timestamp('updated_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::connection($this->getConnection())->dropIfExists('clbrain_settings');
    }
};
