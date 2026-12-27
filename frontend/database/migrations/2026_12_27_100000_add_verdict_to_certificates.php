<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('certificates', function (Blueprint $table) {
            // asli, palsu, tidak_pasti. Null untuk data lama dan yang masih diproses.
            $table->string('verdict', 20)->nullable()->after('is_verified');
        });

        Schema::table('certificate_analysis_results', function (Blueprint $table) {
            $table->longText('checks')->nullable()->after('match_scores');
        });
    }

    public function down(): void
    {
        Schema::table('certificates', function (Blueprint $table) {
            $table->dropColumn('verdict');
        });

        Schema::table('certificate_analysis_results', function (Blueprint $table) {
            $table->dropColumn('checks');
        });
    }
};
