<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Qiick\Settings\Support\StorageIdentifier;

/** Creates the settings store with a unique, non-null natural key. */
return new class extends Migration
{
    public function up(): void
    {
        $driver = Schema::getConnection()->getDriverName();

        Schema::create('settings', function (Blueprint $table) use ($driver): void {
            if (in_array($driver, ['mysql', 'mariadb'], true)) {
                $table->charset('utf8mb4');
                $table->collation('utf8mb4_bin');
            }

            $table->id();
            $table->string('scope', StorageIdentifier::MAX_SCOPE_NAME_LENGTH);
            $table->string('scope_id', StorageIdentifier::MAX_SCOPE_ID_LENGTH)->default('');
            $table->string('group', StorageIdentifier::MAX_GROUP_LENGTH);
            $table->string('key', StorageIdentifier::MAX_KEY_LENGTH);
            $table->json('value')->nullable();
            $table->string('encryption', StorageIdentifier::MAX_ENCRYPTION_DRIVER_LENGTH)->nullable();
            $table->unsignedInteger('revision')->default(1);
            $table->json('metadata')->nullable();
            // The user key of the last authenticated writer; no foreign key, because the package does not own the users table.
            $table->string('updated_by', StorageIdentifier::MAX_PUBLIC_ID_LENGTH)->nullable();
            $table->timestamps();

            $table->unique(['scope', 'scope_id', 'group', 'key'], 'settings_scope_unique');
            $table->index('updated_by', 'settings_updated_by_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('settings');
    }
};
