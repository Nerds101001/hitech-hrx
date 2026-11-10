<?php

namespace App\Support\Seeding;

/**
 * SECURITY (2026-11-10 audit fix): DemoSeeder, DemoManagerSeeder,
 * DemoAccountsSeeder and PermissionSeeder had no environment guard at all
 * -- running `php artisan db:seed` (or `db:seed --class=...`) against
 * production, by habit or by mistake, would create/overwrite real accounts
 * with known demo passwords, or wipe the entire permissions table. Only
 * QuickLoginDevSeeder was ever gated.
 *
 * This refuses outright in the production environment unless the operator
 * explicitly opts in with SEED_ALLOW_IN_PRODUCTION=true in .env for that
 * one run -- deliberately not a CLI flag, so it can't be typed by muscle
 * memory the way --force can.
 */
trait GuardsProduction
{
    /** @return bool true if it is safe to proceed */
    protected function refuseIfProduction(string $what): bool
    {
        if (!app()->environment('production')) {
            return true;
        }
        if (filter_var(env('SEED_ALLOW_IN_PRODUCTION', false), FILTER_VALIDATE_BOOL)) {
            return true;
        }

        $message = "Refusing to run in production: {$what}. Set SEED_ALLOW_IN_PRODUCTION=true in .env for one run if this is genuinely intended, then unset it again.";
        if (isset($this->command) && $this->command) {
            $this->command->error($message);
        } else {
            fwrite(STDERR, $message . "\n");
        }

        return false;
    }
}
