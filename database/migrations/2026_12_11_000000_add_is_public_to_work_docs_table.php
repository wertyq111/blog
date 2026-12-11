<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (!Schema::hasColumn('work_docs', 'is_public')) {
            Schema::table('work_docs', function (Blueprint $table) {
                $table->unsignedTinyInteger('is_public')
                    ->default(0)
                    ->index('index_is_public')
                    ->after('is_pin')
                    ->comment('是否公开 1公开 0私密');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasColumn('work_docs', 'is_public')) {
            Schema::table('work_docs', function (Blueprint $table) {
                $table->dropIndex('index_is_public');
                $table->dropColumn('is_public');
            });
        }
    }
};
