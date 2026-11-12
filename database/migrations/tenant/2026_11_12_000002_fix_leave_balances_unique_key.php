<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
  /**
   * SECURITY (2026-11-11 audit fix): the unique key on leave_balances is
   * (user_id, leave_type_id, tenant_id), but tenant_id is NULL on every row
   * in this install (TenantTrait's own global scope was disabled 2026-08-01
   * -- this is a single-company deployment, there is no tenants table, and
   * tenant_id plays no functional role). MySQL treats NULL as distinct from
   * NULL in a unique index, so this key has never actually fired: two
   * firstOrCreate() races (or AuditLeaveBalances --fix merging stale
   * duplicates, which the audit notes already exists as a workaround) could
   * freely create duplicate (user_id, leave_type_id) rows. Verified 0 rows
   * collide on (user_id, leave_type_id) on prod or local before this.
   */
  public function up(): void
  {
    // The old 3-column unique index is the ONLY index covering user_id and
    // leave_type_id (their `foreign()` calls were never paired with
    // `->constrained()`/`->index()`), so MySQL refuses to drop it while
    // their FKs depend on it ("Cannot drop index ... needed in a foreign
    // key constraint"). Add the new 2-column unique FIRST -- it still
    // covers both FK columns as a left prefix -- then drop the old one.
    Schema::table('leave_balances', function (Blueprint $table) {
      $table->unique(['user_id', 'leave_type_id'], 'uniq_leave_balances_user_type');
    });
    Schema::table('leave_balances', function (Blueprint $table) {
      $table->dropUnique(['user_id', 'leave_type_id', 'tenant_id']);
    });
  }

  public function down(): void
  {
    Schema::table('leave_balances', function (Blueprint $table) {
      $table->unique(['user_id', 'leave_type_id', 'tenant_id']);
    });
    Schema::table('leave_balances', function (Blueprint $table) {
      $table->dropUnique('uniq_leave_balances_user_type');
    });
  }
};
