<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The label tables' schema rules: the old panel's natural unique keys, the
 * `label_id` FK and `labels.user_id` on the configured users table. Each rule
 * is applied only when missing (legacy's 000005 may have applied it), one
 * statement per change so SQLite never mixes an index and a table rebuild.
 */
return new class extends Migration
{
    public function up(): void
    {
        $usersTable = (string) config('client-area.users_table', 'users');

        if (! Schema::hasIndex('labels', ['user_id', 'title'], 'unique')) {
            Schema::table('labels', function (Blueprint $table): void {
                $table->unique(['user_id', 'title']);
            });
        }

        // The create migration's `constrained()` points at `users`; 000005
        // re-pointed it at the configured users table. With the default table
        // the create migration's key already is that rule.
        if (! $this->hasForeignKey('labels', 'user_id', $usersTable, 'cascade')) {
            Schema::table('labels', function (Blueprint $table) use ($usersTable): void {
                $table->dropForeign(['user_id']);
                $table->foreign('user_id')->references('id')->on($usersTable)->cascadeOnDelete();
            });
        }

        if (! Schema::hasIndex('application_labels', ['application_id', 'title'], 'unique')) {
            Schema::table('application_labels', function (Blueprint $table): void {
                $table->unique(['application_id', 'title']);
            });
        }

        // `label_id` keeps the denormalised title/color when the label goes.
        if (! $this->hasForeignKey('application_labels', 'label_id', 'labels', 'set null')) {
            Schema::table('application_labels', function (Blueprint $table): void {
                $table->foreign('label_id')->references('id')->on('labels')->nullOnDelete();
            });
        }
    }

    /**
     * Nothing to undo: where legacy's 000005 created these rules its own
     * `down()` owns them, and rolling back the create migration drops both
     * tables.
     */
    public function down(): void
    {
        // Intentionally empty.
    }

    private function hasForeignKey(string $table, string $column, string $foreignTable, string $onDelete): bool
    {
        foreach (Schema::getForeignKeys($table) as $foreignKey) {
            if ($foreignKey['columns'] === [$column]
                && $foreignKey['foreign_table'] === $foreignTable
                && $foreignKey['foreign_columns'] === ['id']
                && strtolower((string) $foreignKey['on_delete']) === $onDelete) {
                return true;
            }
        }

        return false;
    }
};
