<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
  /**
   * SECURITY (2026-11-11 audit fix): no uniqueness at all on payroll_records
   * -- two concurrent "generate" runs for the same user+period (double-click,
   * or a manual run overlapping the scheduled payroll:auto-generate) could
   * create duplicate draft payroll records. processBulk()'s own existence
   * check is a plain SELECT-then-INSERT with no lock, so it does not close
   * this race by itself. Verified no existing duplicates on prod or local
   * before adding this (0 rows, including soft-deleted, collide on
   * user_id+period as of 2026-11-11).
   */
  public function up(): void
  {
    Schema::table('payroll_records', function (Blueprint $table) {
      $table->unique(['user_id', 'period'], 'uniq_payroll_rec_user_period');
    });
  }

  public function down(): void
  {
    Schema::table('payroll_records', function (Blueprint $table) {
      $table->dropUnique('uniq_payroll_rec_user_period');
    });
  }
};
