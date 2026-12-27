<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('certificates', function (Blueprint $table) {
            $table->string('file_hash', 64)->nullable()->index();
            $table->string('certificate_number', 100)->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('certificates', function (Blueprint $table) {
            $table->dropIndex(['file_hash']);
            $table->dropIndex(['certificate_number']);
            $table->dropColumn(['file_hash', 'certificate_number']);
        });
    }
};
