<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('certificates', function (Blueprint $table) {
            $table->foreignId('event_id')->nullable()->after('user_id')->constrained('events')->nullOnDelete();
            // Lets a guest open their own result without an account
            $table->string('public_token', 64)->nullable()->unique()->after('event_id');
        });
    }

    public function down(): void
    {
        Schema::table('certificates', function (Blueprint $table) {
            $table->dropConstrainedForeignId('event_id');
            $table->dropUnique(['public_token']);
            $table->dropColumn('public_token');
        });
    }
};
