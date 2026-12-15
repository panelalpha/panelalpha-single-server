<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The acting user's FK on `activity_logs` points at the configured users table
 * and survives the user (`nullOnDelete`). Applied only when missing, since
 * legacy's 000005 may have applied it already.
 */
return new class extends Migration
{
    public function up(): void
    {
        $usersTable = (string) config('client-area.users_table', 'users');

        // The create migration's `constrained()->nullOnDelete()` points at
        // `users`; 000005 re-pointed it at the configured users table. With the
        // default table the create migration's key already is that rule.
        if (! $this->hasForeignKey('activity_logs', 'user_id', $usersTable, 'set null')) {
            Schema::table('activity_logs', function (Blueprint $table) use ($usersTable): void {
                $table->dropForeign(['user_id']);
                $table->foreign('user_id')->references('id')->on($usersTable)->nullOnDelete();
            });
        }
    }

    /**
     * Nothing to undo: where legacy's 000005 created the rule it never undid it,
     * and rolling back the create migration drops the table.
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
