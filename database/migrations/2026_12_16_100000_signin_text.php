<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** What an organization's apps put on their sign-in button, e.g. "Login with CakesbyGrace" (SPEC-branding §3). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organizations', function (Blueprint $t) {
            $t->string('signin_text', 40)->nullable()->after('account_name');
        });
    }

    public function down(): void
    {
        Schema::table('organizations', function (Blueprint $t) {
            $t->dropColumn('signin_text');
        });
    }
};
