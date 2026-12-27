<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('settings_group_revisions', function (Blueprint $table): void {
            $table->unsignedInteger('generation')->default(0);
        });

        Schema::create('settings_revision_generations', function (Blueprint $table): void {
            $table->increments('id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('settings_revision_generations');

        if (Schema::hasColumn('settings_group_revisions', 'generation')) {
            Schema::table('settings_group_revisions', function (Blueprint $table): void {
                $table->dropColumn('generation');
            });
        }
    }
};
