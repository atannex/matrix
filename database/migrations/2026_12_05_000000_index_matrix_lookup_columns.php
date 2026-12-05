<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Indexes the columns account deletion and comment threads look rows up by.
 * Only MySQL indexes foreign keys by itself, so on PostgreSQL and SQLite
 * tables made before 1.5 searched them row by row.
 */
return new class extends Migration
{
    public function getConnection(): ?string
    {
        return config('matrix.connection');
    }

    public function up(): void
    {
        foreach ($this->columns() as $table => $columns) {
            $missing = array_filter($columns, fn (string $column) => Schema::hasTable($table) && ! Schema::hasIndex($table, [$column]));

            if ($missing !== []) {
                Schema::table($table, function (Blueprint $t) use ($missing) {
                    foreach ($missing as $column) {
                        $t->index($column);
                    }
                });
            }
        }
    }

    public function down(): void
    {
        // The indexes are also part of the create migration since 1.5; dropping them would leave those tables without.
    }

    /**
     * @return array<string, array<int, string>>
     */
    private function columns(): array
    {
        $tables = [];

        foreach (['view', 'click', 'share', 'reaction', 'rating', 'review', 'comment', 'bookmark', 'follow', 'report'] as $key) {
            $tables[config("matrix.tables.{$key}")] = ['user_id'];
        }

        $tables[config('matrix.tables.comment')] = ['user_id', 'parent_id', 'root_id'];

        return $tables;
    }
};
