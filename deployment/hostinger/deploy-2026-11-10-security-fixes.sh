#!/usr/bin/env bash
#
# Deploys the 2026-11-10 security-audit fix commits (038a04a5a..HEAD) to
# production. Run this from the repo root with Git Bash, after `git pull`
# so your local tree matches what you want live.
#
# Already deployed earlier in this session (do NOT re-run for these):
#   app/Providers/SecurityRouteServiceProvider.php
#   app/Http/Controllers/SecurityLogController.php
#   resources/views/security/index.blade.php
#   resources/views/security/sessions.blade.php
#   storage/app/public/uploads/onboardingDocuments/.htaccess (added directly, not from git)
#   live_data_export.json (deleted from prod app root)
#
# routes/tenant.php is NOT handled by this script -- prod's copy has
# long-standing drift from local, so uploading it wholesale is a known way
# to break every route (see deployment hazard notes in that file's own
# history). Apply the two small changes to prod's own copy by hand -- see
# the printed instructions at the end of this script.
#
# .env.example is not deployed either -- it's just a template. Two real
# .env values need setting by hand on prod when you're ready:
#   TRUSTED_PROXIES=<your host's real edge/CDN IP or CIDR -- confirm with
#     Hostinger support, never '*'>
#   (optional) SEED_ALLOW_IN_PRODUCTION=true, only transiently, if you
#     ever need to deliberately run one of the now-guarded seeders on prod.

set -euo pipefail
cd "$(git rev-parse --show-toplevel)"

ENVFILE="deployment/.env.deploy"
if [ ! -f "$ENVFILE" ]; then
  echo "Missing $ENVFILE" >&2
  exit 1
fi

set -a
# shellcheck disable=SC1090
source <(sed '1s/^\xEF\xBB\xBF//' "$ENVFILE" | grep -v '^#' | tr -d '\r')
set +a

PLINK="/c/Program Files/PuTTY/plink.exe"
PSCP="/c/Program Files/PuTTY/pscp.exe"
BASE_COMMIT="038a04a5a"   # tip before this session's fix commits

# Local PHP (for obfuscate-one.php) -- adjust the glob below if your PHP lives elsewhere.
LOCAL_PHP="$(ls -d /c/laragon/bin/php/php-8* 2>/dev/null | head -1)/php.exe"
if [ ! -x "$LOCAL_PHP" ]; then
  echo "Could not find a local php.exe under /c/laragon/bin/php -- edit LOCAL_PHP in this script." >&2
  exit 1
fi

remote() { "$PLINK" -ssh -P "$HRX_SSH_PORT" -pw "$HRX_SSH_PASSWORD" -batch "$HRX_SSH_USER@$HRX_SSH_HOST" "$@"; }

# Files that already exist on prod and must be drift-checked before patching.
EXISTING_FILES=(
  "app/Console/Commands/SeedVikasData.php"
  "app/Console/Commands/SyncLeaveConfiguration.php"
  "app/Http/Controllers/AccountController.php"
  "app/Http/Controllers/Api/ChatController.php"
  "app/Http/Controllers/Api/ExpenseController.php"
  "app/Http/Controllers/Api/LeaveController.php"
  "app/Http/Controllers/Api/VisitController.php"
  "app/Http/Controllers/AuthController.php"
  "app/Http/Controllers/tenant/AssetController.php"
  "app/Http/Controllers/tenant/AttendanceController.php"
  "app/Http/Controllers/tenant/CustomerSetuMappingController.php"
  "app/Http/Controllers/tenant/EmployeeController.php"
  "app/Http/Controllers/tenant/OnboardingController.php"
  "app/Http/Controllers/tenant/ProbationController.php"
  "app/Http/Controllers/tenant/users/UserDashboardController.php"
  "bootstrap/app.php"
  "database/seeders/DemoAccountsSeeder.php"
  "database/seeders/DemoManagerSeeder.php"
  "database/seeders/DemoSeeder.php"
  "database/seeders/PermissionSeeder.php"
)

# Brand-new files -- nothing on prod to drift-check against.
NEW_FILES=(
  "app/Http/Middleware/ConfigureTrustedProxies.php"
  "app/Support/RoleAssignment.php"
  "app/Support/Seeding/GuardsProduction.php"
)

echo "== 1/3: checking every existing file for prod drift before touching anything =="
# Comparing raw bytes would always "drift" an obfuscated prod file against a
# plain-text git baseline, since eval(gzinflate(base64_decode(...))) re-encodes
# identical source differently depending on compression state -- so decode
# prod's copy first (obfuscate-one.php --decode is a no-op on plain files) and
# compare PHP token streams (ignoring whitespace/comments), not raw bytes.
tokens_match() {
  "$LOCAL_PHP" -r '
    function toks($f) {
      $out = [];
      foreach (token_get_all(file_get_contents($f)) as $t) {
        if (is_array($t)) {
          if ($t[0] === T_WHITESPACE || $t[0] === T_COMMENT || $t[0] === T_DOC_COMMENT) continue;
          $out[] = trim($t[1]);
        } else {
          $out[] = trim($t);
        }
      }
      return $out;
    }
    exit(toks($argv[1]) === toks($argv[2]) ? 0 : 1);
  ' "$1" "$2"
}

DRIFTED=()
for f in "${EXISTING_FILES[@]}"; do
  baseline_tmp="$(mktemp --suffix=.php)"
  git show "${BASE_COMMIT}:${f}" > "$baseline_tmp"

  remote_bytes_tmp="$(mktemp --suffix=.php)"
  if ! remote "cat '$HRX_APP_ROOT/$f' 2>/dev/null" > "$remote_bytes_tmp" || [ ! -s "$remote_bytes_tmp" ]; then
    echo "  MISSING on prod: $f  -- will upload as new"
    rm -f "$baseline_tmp" "$remote_bytes_tmp"
    continue
  fi

  remote_decoded_tmp="$(mktemp --suffix=.php)"
  "$LOCAL_PHP" deployment/hostinger/obfuscate-one.php --decode "$remote_bytes_tmp" > "$remote_decoded_tmp"

  if tokens_match "$baseline_tmp" "$remote_decoded_tmp"; then
    echo "  clean:           $f"
  else
    echo "  DRIFT DETECTED:  $f  (prod has unreleased changes -- skipping, handle by hand)"
    DRIFTED+=("$f")
  fi
  rm -f "$baseline_tmp" "$remote_bytes_tmp" "$remote_decoded_tmp"
done

if [ "${#DRIFTED[@]}" -gt 0 ]; then
  echo ""
  echo "Stopped before uploading anything in DRIFT DETECTED. Those files on prod have"
  echo "content this script didn't expect -- find out why before overwriting them"
  echo "(diff prod's copy against git show ${BASE_COMMIT}:<file> to see what's different)."
  exit 1
fi

echo ""
echo "== 2/3: uploading fixed files (obfuscating first if prod's copy was obfuscated) =="
upload_one() {
  local f="$1" is_new="$2"
  local obfuscated="no"
  if [ "$is_new" = "no" ]; then
    first_bytes=$(remote "cd $HRX_APP_ROOT && head -c 400 '$f' 2>/dev/null" || true)
    if echo "$first_bytes" | grep -q "eval(gzinflate"; then
      obfuscated="yes"
    fi
  fi

  if [ "$obfuscated" = "yes" ]; then
    echo "  $f is obfuscated on prod -- re-obfuscating the fixed version first"
    local tmp="$(mktemp --suffix=.php)"
    "$LOCAL_PHP" deployment/hostinger/obfuscate-one.php "$f" "$tmp"
    "$PSCP" -P "$HRX_SSH_PORT" -pw "$HRX_SSH_PASSWORD" -batch "$tmp" "$HRX_SSH_USER@$HRX_SSH_HOST:$HRX_APP_ROOT/$f"
    rm -f "$tmp"
  else
    "$PSCP" -P "$HRX_SSH_PORT" -pw "$HRX_SSH_PASSWORD" -batch "$f" "$HRX_SSH_USER@$HRX_SSH_HOST:$HRX_APP_ROOT/$f"
  fi
  echo "  uploaded: $f"
}

for f in "${EXISTING_FILES[@]}"; do upload_one "$f" "no"; done
for f in "${NEW_FILES[@]}"; do upload_one "$f" "yes"; done

echo ""
echo "== 3/3: clearing caches and confirming the app still responds =="
remote "cd $HRX_APP_ROOT && $HRX_PHP artisan route:clear && $HRX_PHP artisan view:clear && $HRX_PHP artisan config:clear"
curl -s -o /dev/null -w "home page: %{http_code}\n" "https://hrx.hitechgroup.in/"
curl -s -o /dev/null -w "login page: %{http_code}\n" "https://hrx.hitechgroup.in/auth/login"

cat <<'EOF'

Done with the scripted files. Two things still need doing by hand:

1. routes/tenant.php -- prod's copy has its own drift, so it was NOT
   touched by this script. Apply these two changes to PROD'S OWN copy
   (ssh in, edit routes/tenant.php there directly, or pull it down,
   patch, and push back just that file after reviewing the diff against
   prod's current content):

   a) Remove the line (just after the `// --- GUEST ROUTES ---` comment,
      inside `Route::middleware(['web'])->group(function () {`):
        Route::post('/auth/login', [AuthController::class, 'loginPost'])->name('auth.loginPost');
      (keep the GET /auth/login line above it -- only the POST line goes)

   b) In the payroll route group (search for `payroll/generate`), nest
      generate/bulkApprove/publishSingle/destroyAjax and the three
      payroll/salary-import/* routes inside their own
      `Route::middleware(['role_or_permission:admin|hr|accounts|payroll.process'])->group(function () { ... });`
      -- see the current routes/tenant.php in git (around line 249) for
      the exact shape to copy.

   After editing, run `php artisan route:clear` on prod again and verify
   with: php artisan route:list --name=auth.loginPost -v   (should show
   exactly one route, carrying ThrottleRequests:login)

2. Set the two .env values on prod when ready (see the comment at the
   top of this script): TRUSTED_PROXIES, and SEED_ALLOW_IN_PRODUCTION
   only transiently if you ever need it.
EOF
