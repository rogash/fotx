<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $table->boolean('has_minors')->default(false)->after('show_in_catalog');
            $table->string('access_code', 40)->nullable()->after('has_minors');
            $table->timestamp('closed_at')->nullable()->after('access_code');
        });
    }

    public function down(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $table->dropColumn(['has_minors', 'access_code', 'closed_at']);
        });
    }
};
