<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
  /**
   * SECURITY/CORRECTNESS (2026-11-11 audit fix): draft generation used to
   * permanently delete one-time PayrollAdjustment rows and mark loans
   * 'repaid' immediately, before any approval happened. Regenerating a
   * draft (a normal part of the workflow -- correcting attendance, re-
   * running generate) silently lost that adjustment/loan data for good.
   * These columns record which adjustment/loan IDs a draft *would* consume
   * so the actual delete/mark-repaid can happen once, at approval time.
   */
  public function up(): void
  {
    Schema::table('payroll_records', function (Blueprint $table) {
      $table->json('pending_consumed_adjustment_ids')->nullable()->after('month_calculation_mode');
      $table->json('pending_consumed_loan_ids')->nullable()->after('pending_consumed_adjustment_ids');
    });
  }

  public function down(): void
  {
    Schema::table('payroll_records', function (Blueprint $table) {
      $table->dropColumn(['pending_consumed_adjustment_ids', 'pending_consumed_loan_ids']);
    });
  }
};
