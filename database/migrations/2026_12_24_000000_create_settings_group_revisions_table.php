<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Keeps each group's revision in a row of its own, so a writer can lock it by primary key.
 * A locking read of a group without settings takes a gap lock on InnoDB, and two first writes
 * for different owners then deadlock.
 *
 * No backfill: a group without a row here still takes its revision from its `settings` rows, and
 * its next write creates the row. Collations match `settings`, so both tables agree on identity.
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

        Schema::create('settings_group_revisions', function (Blueprint $table) use ($caseExactCollation): void {
            if ($caseExactCollation !== null) {
                $table->charset('utf8mb4');
                $table->collation($caseExactCollation);
            }

            $table->string('scope', 32);
            $table->string('scope_id', 64)->default('');
            // The organisation UUID, or '' outside an organisation, as in settings.organisation_key.
            $table->string('organisation_key', 36)->default('');
            $table->string('group', 64);
            $table->unsignedInteger('revision')->default(0);

            $table->primary(['scope', 'scope_id', 'organisation_key', 'group'], 'settings_group_revisions_primary');
            $table->index('organisation_key', 'settings_group_revisions_organisation_key_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('settings_group_revisions');
    }
};
