<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * `group` is nullable: existing flows keep a NULL group and remain the default flow of their model.
     * The unique index prevents duplicate named groups for a model. Databases treat NULLs as distinct in
     * unique indexes, so the uniqueness of the default (NULL group) flow is enforced by `ProcessApproval::createFlow()`.
     */
    public function up(): void
    {
        Schema::table('process_approval_flows', static function (Blueprint $table) {
            $table->string('group', 100)->nullable()->after('approvable_type');
            $table->unique(['approvable_type', 'group']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasColumn('process_approval_flows', 'group')) {
            Schema::table('process_approval_flows', static function (Blueprint $table) {
                // The index must be dropped first, otherwise SQLite fails to drop the column
                $table->dropUnique(['approvable_type', 'group']);
                $table->dropColumn('group');
            });
        }
        \RingleSoft\LaravelProcessApproval\Models\ProcessApprovalFlow::flushGroupSupport();
    }
};
