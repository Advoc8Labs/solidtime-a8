<?php

declare(strict_types=1);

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
        Schema::table('members', function (Blueprint $table): void {
            // Billable utilization target in percent of available capacity, null: use the organization defaults
            $table->unsignedSmallInteger('utilization_target')->nullable();
            // Contract cap (freelancers and crew): maximum seconds per period
            $table->unsignedInteger('contract_cap_seconds')->nullable();
            // month or contract (ContractCapPeriod), contract is the availability window of the member
            $table->string('contract_cap_period')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('members', function (Blueprint $table): void {
            $table->dropColumn(['utilization_target', 'contract_cap_seconds', 'contract_cap_period']);
        });
    }
};
