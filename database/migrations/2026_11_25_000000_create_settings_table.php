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
 *
 * `organisation_id` is the organisation a row belongs to: its own id for the
 * `organisation` scope, the organisation of a user's per-organisation setting,
 * null otherwise. `organisation_key` is a stored generated copy that is `''`
 * when null, so the unique key never relies on NULL (which every engine treats
 * as distinct) and a user can hold one row per organisation and one global row.
 * `value_version` is the shape version of `value`, so a definition can upcast an
 * older shape on read without migrating (possibly encrypted) rows.
 */
return new class extends Migration
{
    public function up(): void
    {
        $connection = Schema::getConnection();
        // The key is text on every engine: MariaDB's native uuid type refuses ''.
        $organisationIdText = match ($connection->getDriverName()) {
            'pgsql' => 'organisation_id::text',
            'mysql', 'mariadb' => 'CAST(organisation_id AS CHAR(36))',
            default => 'organisation_id',
        };
        $caseExactCollation = match (true) {
            // isMaria() reads the server, so it also works behind the mysql driver.
            $connection instanceof MySqlConnection => $connection->isMaria() ? 'utf8mb4_nopad_bin' : 'utf8mb4_0900_bin',
            default => null,
        };

        Schema::create('settings', function (Blueprint $table) use ($caseExactCollation, $organisationIdText): void {
            if ($caseExactCollation !== null) {
                $table->charset('utf8mb4');
                $table->collation($caseExactCollation);
            }

            $table->id();
            $table->string('scope', 32);
            $table->string('scope_id', 36)->default('');
            $table->uuid('organisation_id')->nullable();
            $table->string('group', 64);
            $table->string('key', 191);
            $table->json('value')->nullable();
            // `v2:<cipher>:<key id>` (31 characters today) or the legacy `laravel-v1`;
            // 64 leaves room for a longer cipher name or a later format version.
            $table->string('encryption', 64)->nullable();
            $table->smallInteger('value_version')->default(1);
            $table->unsignedInteger('revision')->default(1);
            $table->json('metadata')->nullable();
            // The user key of the last authenticated writer; no foreign key, because the package does not own the users table.
            $table->string('updated_by', 36)->nullable();
            $table->dateTime('created_at');
            $table->dateTime('updated_at');
            $table->string('organisation_key', 36)->storedAs("COALESCE({$organisationIdText}, '')");

            $table->unique(['scope', 'scope_id', 'organisation_key', 'group', 'key'], 'settings_scope_unique');
            $table->index('organisation_id', 'settings_organisation_id_index');
            $table->index('updated_by', 'settings_updated_by_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('settings');
    }
};
