<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A sign-in address may carry its one app's own brand instead of the organization's (SPEC-branding §4.1). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('app_domains', fn (Blueprint $t) => $t->json('app_brand')->nullable());
    }

    public function down(): void
    {
        Schema::table('app_domains', fn (Blueprint $t) => $t->dropColumn('app_brand'));
    }
};
