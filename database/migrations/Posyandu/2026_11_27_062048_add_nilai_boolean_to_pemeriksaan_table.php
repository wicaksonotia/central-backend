<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('posyandu')
            ->table('pemeriksaan', function (Blueprint $table) {
                $table->boolean('nilai_boolean')
                    ->nullable()
                    ->after('nilai_teks');
            });
    }

    public function down(): void
    {
        Schema::connection('posyandu')
            ->table('pemeriksaan', function (Blueprint $table) {
                $table->dropColumn('nilai_boolean');
            });
    }
};
