<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A8 R13: indexes for the resourcing and utilization read paths.
 */
return new class extends Migration
{
    /**
     * PostgreSQL cannot build or drop an index concurrently inside a transaction.
     *
     * @var bool
     */
    public $withinTransaction = false;

    /**
     * @var array<string, string>
     */
    private array $indexes = [
        // Team, load, my plan and utilization look up plan lines by member_id alone (no organization_id), so the
        // (organization_id, member_id) index can not serve them; also covers the member FK (cascade on member delete).
        'project_allocations_member_id_project_id_index' => 'project_allocations (member_id, project_id)',
        // FK of the version author: deleting a member nulls it, which scanned plan_versions without this index.
        'plan_versions_created_by_member_id_index' => 'plan_versions (created_by_member_id)',
    ];

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $concurrently = DB::transactionLevel() === 0 ? ' CONCURRENTLY' : '';
        foreach ($this->indexes as $name => $definition) {
            DB::statement('CREATE INDEX'.$concurrently.' IF NOT EXISTS '.$name.' ON '.$definition);
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $concurrently = DB::transactionLevel() === 0 ? ' CONCURRENTLY' : '';
        foreach (array_keys($this->indexes) as $name) {
            DB::statement('DROP INDEX'.$concurrently.' IF EXISTS '.$name);
        }
    }
};
