<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Creates the settings store with a unique, non-null natural key.
 *
 * MySQL and MariaDB use NO PAD binary collations: `utf8mb4_bin` is PAD SPACE,
 * so `'key'` and `'key '` would be equal there but not on PostgreSQL or SQLite.
 * Date columns are `dateTime`, never MySQL `TIMESTAMP`, so they survive 2038
 * and carry no database time-zone default; writers supply UTC explicitly.
 */
return new class extends Migration
{
    public function up(): void
    {
        $connection = Schema::getConnection();
        $caseExactCollation = match (true) {
            // isMaria() reads the server, so it also works behind the mysql driver.
            $connection instanceof MySqlConnection => $connection->isMaria() ? 'utf8mb4_nopad_bin' : 'utf8mb4_0900_bin',
            default => null,
        };

        Schema::create('settings', function (Blueprint $table) use ($caseExactCollation): void {
            if ($caseExactCollation !== null) {
                $table->charset('utf8mb4');
                $table->collation($caseExactCollation);
            }

            $table->id();
            $table->string('scope', 32);
            $table->string('scope_id', 36)->default('');
            $table->string('group', 64);
            $table->string('key', 191);
            $table->json('value')->nullable();
            // `v2:<cipher>:<key id>` (31 characters today) or the legacy `laravel-v1`;
            // 64 leaves room for a longer cipher name or a later format version.
            $table->string('encryption', 64)->nullable();
            $table->unsignedInteger('revision')->default(1);
            $table->json('metadata')->nullable();
            // The user key of the last authenticated writer; no foreign key, because the package does not own the users table.
            $table->string('updated_by', 36)->nullable();
            $table->dateTime('created_at');
            $table->dateTime('updated_at');

            $table->unique(['scope', 'scope_id', 'group', 'key'], 'settings_scope_unique');
            $table->index('updated_by', 'settings_updated_by_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('settings');
    }
};
