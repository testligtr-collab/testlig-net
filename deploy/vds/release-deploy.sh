#!/usr/bin/env bash
# Testlig VDS release deploy — activate a prepared release tarball.
# Usage: testlig-release-deploy.sh <git-sha> <tarball-path>
# Preserves: shared/.env.local, DB, certs, uploads. Never drops schema/data.
set -euo pipefail

SHA="${1:?git sha required}"
TARBALL="${2:?tarball path required}"
# TESTLIG_RELEASE_SITE_ROOT is only for isolated PHPUnit deploy tests; production workflows must leave it unset.
SITE_ROOT="${TESTLIG_RELEASE_SITE_ROOT:-/home/testlig.net}"
RELEASES_DIR="${SITE_ROOT}/releases"
SHARED_DIR="${SITE_ROOT}/shared"
APP_LINK="${SITE_ROOT}/app"
KEEP_RELEASES="${KEEP_RELEASES:-5}"
PHP_BIN="${PHP_BIN:-/usr/local/lsws/lsphp83/bin/php}"
COMPOSER_BIN="${COMPOSER_BIN:-/usr/bin/composer}"
APP_USER="${APP_USER:-testl3865}"
APP_GROUP="${APP_GROUP:-testl3865}"
HEALTH_URL="${HEALTH_URL:-https://127.0.0.1/health}"
HEALTH_HOST="${HEALTH_HOST:-testlig.net}"
# TESTLIG_RELEASE_LSWSCTRL and the OLS wait budgets are only for isolated PHPUnit deploy tests.
# Production workflows must leave them unset.
LSWSCTRL="${TESTLIG_RELEASE_LSWSCTRL:-/usr/local/lsws/bin/lswsctrl}"
OLS_RELEASE_INTERVAL="${TESTLIG_RELEASE_OLS_INTERVAL:-2}"
OLS_RELEASE_BUDGET="${TESTLIG_RELEASE_OLS_BUDGET:-30}"
OLS_STOP_BUDGET="${TESTLIG_RELEASE_OLS_STOP_BUDGET:-15}"
# TESTLIG_RELEASE_CRON_FILE is only for isolated PHPUnit deploy tests; production writes /etc/cron.d/testlig.
CRON_FILE="${TESTLIG_RELEASE_CRON_FILE:-/etc/cron.d/testlig}"

log() { printf '[deploy] %s\n' "$*"; }
die() { printf '[deploy] ERROR: %s\n' "$*" >&2; exit 1; }

safe_output() {
  printf '%s' "$1" | tr '\r\n' '  ' | head -c 400
}

# One valid X-Testlig-Release header, same rule as the deploy served-release check.
observed_release_from_headers() {
  local text="$1"
  local count=0
  local value=""
  local line=""
  local lower=""
  while IFS= read -r line || [[ -n "$line" ]]; do
    line="${line%$'\r'}"
    lower="$(printf '%s' "$line" | tr '[:upper:]' '[:lower:]')"
    case "$lower" in
      x-testlig-release:*)
        count=$((count + 1))
        value="${lower#x-testlig-release:}"
        value="${value#"${value%%[![:space:]]*}"}"
        value="${value%"${value##*[![:space:]]}"}"
        ;;
    esac
  done <<<"$text"
  if [[ "$count" -eq 1 ]] && printf '%s' "$value" | grep -Eq '^[0-9a-f]{40}$'; then
    printf '%s' "$value"
    return 0
  fi
  printf ''
}

observe_local_release() {
  local headers=""
  headers="$(curl -sk --max-time 15 -D - -o /dev/null \
    --resolve "${HEALTH_HOST}:443:127.0.0.1" \
    "https://${HEALTH_HOST}/" || true)"
  observed_release_from_headers "$headers"
}

# Poll local homepage until the expected SHA is served, or the budget ends.
# Sets LOCAL_RELEASE_OBSERVED and LOCAL_RELEASE_WAIT. Returns 0 on match.
wait_for_local_release() {
  local budget="$1"
  local waited=0
  local observed=""
  LOCAL_RELEASE_OBSERVED=""
  LOCAL_RELEASE_WAIT=0
  while true; do
    observed="$(observe_local_release)"
    LOCAL_RELEASE_OBSERVED="$observed"
    LOCAL_RELEASE_WAIT="$waited"
    if [[ "$observed" == "$SHA" ]]; then
      return 0
    fi
    if (( waited >= budget )); then
      return 1
    fi
    sleep "$OLS_RELEASE_INTERVAL"
    waited=$((waited + OLS_RELEASE_INTERVAL))
  done
}

log_local_release() {
  log "local_release_observed=${LOCAL_RELEASE_OBSERVED}"
  log "local_release_wait_s=${LOCAL_RELEASE_WAIT}"
}

ols_status_is_stopped() {
  local text=""
  text="$(printf '%s' "$1" | tr '[:upper:]' '[:lower:]')"
  [[ "$text" == *"not running"* || "$text" == *"stopped"* ]]
}

wait_for_ols_stop() {
  local waited=0
  local status_output=""
  local status_code=0
  while (( waited < OLS_STOP_BUDGET )); do
    set +e
    status_output="$("$LSWSCTRL" status 2>&1)"
    status_code=$?
    set -e
    log "ols_status_status=${status_code}"
    log "ols_status_output=$(safe_output "$status_output")"
    if ols_status_is_stopped "$status_output"; then
      return 0
    fi
    sleep 1
    waited=$((waited + 1))
  done
  return 0
}

# Detached LSAPI workers can survive lswsctrl stop/start and keep serving a resolved old
# release path (X-Testlig-Release stays on the previous SHA). Recycle only lsphp
# processes running as APP_USER (that uid serves only this vhost).
#
# Single match helper: prints matching PIDs (one per line). Match logic lives only here.
each_matching_site_lsphp() {
  local expected_uid="$1"
  local pid_dir pid comm status_line uid_field cwd_real cmdline
  shopt -s nullglob
  for pid_dir in /proc/[0-9]*; do
    pid="${pid_dir##*/}"
    [[ -r "${pid_dir}/comm" ]] || continue
    comm="$(tr -d '\0\r\n' <"${pid_dir}/comm" 2>/dev/null || true)"
    [[ "$comm" == "lsphp" ]] || continue
    [[ -r "${pid_dir}/status" ]] || continue
    status_line="$(grep -E '^Uid:' "${pid_dir}/status" 2>/dev/null || true)"
    uid_field="$(printf '%s' "$status_line" | awk '{print $2}')"
    [[ "$uid_field" == "$expected_uid" ]] || continue
    # Detached LSAPI workers run with cwd=/usr/local/lsws/lsphpXX/bin and argv "lsphp"
    # (observed in deploy logs), so cwd/cmdline never name the site. APP_USER's uid is
    # dedicated to this vhost; uid + comm is the match.
    printf '%s\n' "$pid"
  done
}

# Inventory every lsphp (any uid) before recycle so unmatched cases are diagnosable.
log_lsphp_inventory() {
  local seen=0 pid_dir pid comm status_line uid_field ppid_field cwd_real cmdline cmd_trim
  shopt -s nullglob
  for pid_dir in /proc/[0-9]*; do
    pid="${pid_dir##*/}"
    [[ -r "${pid_dir}/comm" ]] || continue
    comm="$(tr -d '\0\r\n' <"${pid_dir}/comm" 2>/dev/null || true)"
    [[ "$comm" == "lsphp" ]] || continue
    uid_field="?"
    ppid_field="?"
    if [[ -r "${pid_dir}/status" ]]; then
      status_line="$(grep -E '^Uid:' "${pid_dir}/status" 2>/dev/null || true)"
      uid_field="$(printf '%s' "$status_line" | awk '{print $2}')"
      [[ -n "$uid_field" ]] || uid_field="?"
      status_line="$(grep -E '^PPid:' "${pid_dir}/status" 2>/dev/null || true)"
      ppid_field="$(printf '%s' "$status_line" | awk '{print $2}')"
      [[ -n "$ppid_field" ]] || ppid_field="?"
    fi
    cwd_real="$(readlink -f "${pid_dir}/cwd" 2>/dev/null || true)"
    [[ -n "$cwd_real" ]] || cwd_real="-"
    cmdline="$(tr '\0' ' ' <"${pid_dir}/cmdline" 2>/dev/null || true)"
    cmdline="$(printf '%s' "$cmdline" | tr -d '\r\n')"
    cmd_trim="${cmdline:0:120}"
    log "lsphp_seen pid=${pid} uid=${uid_field} ppid=${ppid_field} cwd=${cwd_real} cmd=${cmd_trim}"
    seen=$((seen + 1))
    if (( seen >= 30 )); then
      break
    fi
  done
  log "lsphp_seen_logged=${seen}"
}

recycle_site_lsphp() {
  local uid="" pid
  local matched=0 term_ok=0 term_fail=0 kill_ok=0 kill_fail=0
  local -a pids=()
  # Isolated PHPUnit fixtures record that recycle ran without needing real /proc workers.
  if [[ -n "${TESTLIG_LSWS_LOG:-}" ]]; then
    printf 'lsphp-recycle\n' >>"$TESTLIG_LSWS_LOG"
  fi
  if ! uid="$(id -u "$APP_USER" 2>/dev/null)"; then
    log "lsphp_recycle=uid_lookup_failed"
    return 1
  fi
  if ! printf '%s' "$uid" | grep -Eq '^[0-9]+$'; then
    log "lsphp_recycle=uid_lookup_failed"
    return 1
  fi
  log "lsphp_recycle_uid=${uid}"
  log_lsphp_inventory
  while IFS= read -r pid || [[ -n "${pid:-}" ]]; do
    [[ -n "${pid:-}" ]] || continue
    pids+=("$pid")
  done < <(each_matching_site_lsphp "$uid")
  matched=${#pids[@]}
  log "lsphp_recycle_matched=${matched}"
  if [[ "$matched" -eq 0 ]]; then
    log "lsphp_recycle=no_match"
  fi
  for pid in "${pids[@]}"; do
    if kill -TERM "$pid" 2>/dev/null; then
      term_ok=$((term_ok + 1))
    else
      term_fail=$((term_fail + 1))
    fi
  done
  log "lsphp_recycle_term_ok=${term_ok}"
  log "lsphp_recycle_term_fail=${term_fail}"
  sleep 1
  for pid in "${pids[@]}"; do
    [[ -d "/proc/${pid}" ]] || continue
    if kill -KILL "$pid" 2>/dev/null; then
      kill_ok=$((kill_ok + 1))
    else
      kill_fail=$((kill_fail + 1))
    fi
  done
  log "lsphp_recycle_kill_ok=${kill_ok}"
  log "lsphp_recycle_kill_fail=${kill_fail}"
  log "lsphp_recycle=done"
  return 0
}

[[ -f "$TARBALL" ]] || die "tarball missing: $TARBALL"
[[ -x "$PHP_BIN" ]] || die "PHP binary missing: $PHP_BIN"
[[ -d "$SHARED_DIR" ]] || die "shared dir missing: $SHARED_DIR"
[[ -f "$SHARED_DIR/.env.local" ]] || die "shared/.env.local missing — refuse to deploy without env"
command -v "$COMPOSER_BIN" >/dev/null || die "composer missing"

umask 022
TS="$(date -u +%Y%m%dT%H%M%SZ)"
SHORT_SHA="$(printf '%s' "$SHA" | cut -c1-12)"
RELEASE_NAME="${TS}-${SHORT_SHA}"
RELEASE_DIR="${RELEASES_DIR}/${RELEASE_NAME}"
PREV_TARGET=""

if [[ -L "$APP_LINK" ]]; then
  PREV_TARGET="$(readlink -f "$APP_LINK" || true)"
elif [[ -d "$APP_LINK" ]]; then
  die "app is a real directory, not a symlink — run bootstrap first"
fi

mkdir -p "$RELEASE_DIR"
log "extracting to ${RELEASE_DIR}"
tar -xzf "$TARBALL" -C "$RELEASE_DIR"

# The workflow packs REVISION with the SHA it packaged. A bundle that names another SHA than the one being
# activated must never be switched in. A tarball without REVISION (older bundle) is still accepted.
if [[ -f "$RELEASE_DIR/REVISION" ]]; then
  PACKED_SHA="$(tr -d '[:space:]' <"$RELEASE_DIR/REVISION")"
  if [[ "$PACKED_SHA" != "$SHA" ]]; then
    rm -rf "$RELEASE_DIR"
    die "packaged REVISION does not match the deploy sha; release not activated"
  fi
fi

# Never ship secrets from the archive; always use shared env.
rm -f "$RELEASE_DIR/.env.local" "$RELEASE_DIR/.env.*.local" 2>/dev/null || true
install -m 640 -o "$APP_USER" -g "$APP_GROUP" "$SHARED_DIR/.env.local" "$RELEASE_DIR/.env.local"

# Ensure prod marker exists without overwriting operator local secrets.
if [[ ! -f "$RELEASE_DIR/.env" ]]; then
  printf 'APP_ENV=prod\n' >"$RELEASE_DIR/.env"
  chown "$APP_USER:$APP_GROUP" "$RELEASE_DIR/.env"
  chmod 640 "$RELEASE_DIR/.env"
fi

# Shared writable paths (create if absent; link into release).
mkdir -p "$SHARED_DIR/var/log" "$SHARED_DIR/public/uploads"
# Private persistent homework PDF storage outside releases/ (never symlinked into release, never web-accessible).
install -d -m 700 -o "$APP_USER" -g "$APP_GROUP" "$SHARED_DIR/var/homework-pdf"
install -d -m 700 -o "$APP_USER" -g "$APP_GROUP" "$SHARED_DIR/var/backups"
install -d -m 700 -o "$APP_USER" -g "$APP_GROUP" "$SHARED_DIR/var/homework-pdf-quarantine"
# One-way, copy-only adoption of PDFs that older code kept inside a release directory (var/homework-pdf).
# Every existing release is scanned, not only the previous one, because KEEP_RELEASES pruning below would otherwise
# delete a PDF that only lives in an older release. Rules: never delete or overwrite a PDF; identical bytes already
# in shared are fine; a name collision with different bytes, a symlinked destination or an unreadable source aborts
# the deploy before activation (the release dir is removed, the app symlink is untouched). Files that do not look
# like durable store keys are left alone and only reported. Ownership, DB record and SHA verification of adopted
# files is an operator step documented in docs/architecture-homework-pdf-scan.md.
SHARED_PDF_DIR="$SHARED_DIR/var/homework-pdf"
pdf_copied=0
pdf_identical=0
pdf_skipped=0
for old_release in "$RELEASES_DIR"/*/; do
  old_release="${old_release%/}"
  [[ -d "$old_release" && ! -L "$old_release" && "$old_release" != "$RELEASE_DIR" ]] || continue
  old_pdf_dir="$old_release/var/homework-pdf"
  [[ -d "$old_pdf_dir" && ! -L "$old_pdf_dir" ]] || continue
  for pdf_obj in "$old_pdf_dir"/*; do
    [[ -e "$pdf_obj" || -L "$pdf_obj" ]] || continue
    pdf_base="$(basename "$pdf_obj")"
    if [[ -L "$pdf_obj" || ! -f "$pdf_obj" || ! "$pdf_base" =~ ^[0-9a-f]{32}\.bin$ ]]; then
      pdf_skipped=$((pdf_skipped + 1))
      log "homework PDF migration: skipped non-key entry $pdf_base in $(basename "$old_release")"
      continue
    fi
    pdf_dest="$SHARED_PDF_DIR/$pdf_base"
    if [[ -L "$pdf_dest" ]]; then
      rm -rf "$RELEASE_DIR"
      die "homework PDF migration: shared destination is a symlink: $pdf_base; release not activated"
    fi
    if [[ -e "$pdf_dest" ]]; then
      if cmp -s "$pdf_obj" "$pdf_dest"; then
        pdf_identical=$((pdf_identical + 1))
        continue
      fi
      rm -rf "$RELEASE_DIR"
      die "homework PDF migration: $pdf_base differs between $(basename "$old_release") and shared storage; release not activated"
    fi
    if ! install -m 600 -o "$APP_USER" -g "$APP_GROUP" "$pdf_obj" "$pdf_dest"; then
      rm -rf "$RELEASE_DIR"
      die "homework PDF migration: could not copy $pdf_base; release not activated"
    fi
    pdf_copied=$((pdf_copied + 1))
  done
done
log "homework PDF migration: copied=$pdf_copied identical=$pdf_identical skipped=$pdf_skipped"
if [[ -d "$RELEASE_DIR/var" ]]; then
  rm -rf "$RELEASE_DIR/var/log"
else
  mkdir -p "$RELEASE_DIR/var"
fi
ln -sfn ../../shared/var/log "$RELEASE_DIR/var/log"
mkdir -p "$RELEASE_DIR/public"
if [[ -e "$RELEASE_DIR/public/uploads" || -L "$RELEASE_DIR/public/uploads" ]]; then
  rm -rf "$RELEASE_DIR/public/uploads"
fi
ln -sfn ../../shared/public/uploads "$RELEASE_DIR/public/uploads"

# OLS front-controller rewrite (must exist; CyberPanel uses public/.htaccess)
if [[ ! -f "$RELEASE_DIR/public/.htaccess" ]]; then
  if [[ -f "$SHARED_DIR/public/.htaccess" ]]; then
    install -m 644 -o "$APP_USER" -g "$APP_GROUP" "$SHARED_DIR/public/.htaccess" "$RELEASE_DIR/public/.htaccess"
  else
    cat >"$RELEASE_DIR/public/.htaccess" <<'HTA'
DirectoryIndex index.php
<IfModule mod_rewrite.c>
    RewriteEngine On
    RewriteCond %{HTTP:Authorization} .
    RewriteRule ^ - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]
    RewriteCond %{REQUEST_FILENAME} !-f
    RewriteRule ^ index.php [L]
</IfModule>
HTA
    chown "$APP_USER:$APP_GROUP" "$RELEASE_DIR/public/.htaccess"
  fi
fi
# Keep a golden copy for future releases
mkdir -p "$SHARED_DIR/public"
cp -f "$RELEASE_DIR/public/.htaccess" "$SHARED_DIR/public/.htaccess"
chown "$APP_USER:$APP_GROUP" "$SHARED_DIR/public/.htaccess" || true

printf '%s\n' "$SHA" >"$RELEASE_DIR/REVISION"
chown -R "$APP_USER:$APP_GROUP" "$RELEASE_DIR"

run_app() {
  # Run as app user when possible; fall back to root with COMPOSER_ALLOW_SUPERUSER.
  if command -v runuser >/dev/null 2>&1; then
    runuser -u "$APP_USER" -- env HOME="$SITE_ROOT" COMPOSER_HOME="$SITE_ROOT/.composer" "$@"
  else
    env HOME="$SITE_ROOT" COMPOSER_HOME="$SITE_ROOT/.composer" COMPOSER_ALLOW_SUPERUSER=1 "$@"
  fi
}

cd "$RELEASE_DIR"
log "composer install (no-dev)"
export COMPOSER_ALLOW_SUPERUSER=1
run_app "$PHP_BIN" "$COMPOSER_BIN" install \
  --no-dev \
  --prefer-dist \
  --no-interaction \
  --no-progress \
  --optimize-autoloader \
  --classmap-authoritative \
  --no-scripts

log "composer dump-autoload + auto-scripts (prod)"
run_app "$PHP_BIN" "$COMPOSER_BIN" dump-autoload --optimize --classmap-authoritative --no-interaction
# Run Symfony install scripts explicitly in prod.
run_app "$PHP_BIN" bin/console cache:clear --env=prod --no-warmup --no-interaction || true
run_app "$PHP_BIN" bin/console assets:install public --env=prod --no-interaction || true
run_app "$PHP_BIN" bin/console importmap:install --env=prod --no-interaction || true

log "doctrine migrations (no data drop)"
run_app "$PHP_BIN" bin/console doctrine:migrations:migrate --no-interaction --all-or-nothing --env=prod

log "asset-map compile + cache warmup"
run_app "$PHP_BIN" bin/console asset-map:compile --env=prod --no-interaction || true
run_app "$PHP_BIN" bin/console cache:warmup --env=prod --no-interaction

chown -R "$APP_USER:$APP_GROUP" "$RELEASE_DIR"
# OLS needs write to var/cache
chmod -R ug+rwX "$RELEASE_DIR/var" || true

rollback() {
  if [[ -n "$PREV_TARGET" && -d "$PREV_TARGET" ]]; then
    log "rollback -> $PREV_TARGET"
    if [[ "$PREV_TARGET" == "$RELEASES_DIR"/* ]]; then
      ln -sfn "releases/$(basename "$PREV_TARGET")" "$APP_LINK"
    else
      ln -sfn "$PREV_TARGET" "$APP_LINK"
    fi
  fi
}

log "atomic symlink switch"
ln -sfn "releases/${RELEASE_NAME}" "$APP_LINK"
# Ensure OLS re-reads .htaccess after the docroot symlink change.
touch "$APP_LINK/public/.htaccess" 2>/dev/null || true
if [[ ! -x "$LSWSCTRL" ]]; then
  log "ols_restart=skipped"
else
  # Soft restart (SIGUSR1). Stale served SHA falls back once to stop, recycle detached
  # site lsphp workers, start, then re-check. Persistent mismatch fails the deploy.
  set +e
  restart_output="$("$LSWSCTRL" restart 2>&1)"
  restart_status=$?
  set -e
  log "ols_restart_status=${restart_status}"
  log "ols_restart_output=$(safe_output "$restart_output")"

  if wait_for_local_release "$OLS_RELEASE_BUDGET"; then
    log_local_release
  else
    log_local_release
    set +e
    stop_output="$("$LSWSCTRL" stop 2>&1)"
    stop_status=$?
    set -e
    log "ols_stop_status=${stop_status}"
    log "ols_stop_output=$(safe_output "$stop_output")"
    wait_for_ols_stop
    recycle_site_lsphp || log "lsphp_recycle=failed (continuing to start OLS)"
    set +e
    start_output="$("$LSWSCTRL" start 2>&1)"
    start_status=$?
    set -e
    log "ols_start_status=${start_status}"
    log "ols_start_output=$(safe_output "$start_output")"

    if wait_for_local_release "$OLS_RELEASE_BUDGET"; then
      log_local_release
    else
      log_local_release
      log "local_release_mismatch after lsphp recycle; rolling back"
      rollback
      die "local release SHA still mismatched after OLS recycle; rolled back"
    fi
  fi
fi

# Health check from localhost (health-restrict allows 127.0.0.1)
log "health check"
HEALTH_CODE="$(curl -sk -o /tmp/testlig-health.json -w '%{http_code}' \
  --resolve "${HEALTH_HOST}:443:127.0.0.1" \
  -H "Host: ${HEALTH_HOST}" \
  "$HEALTH_URL" || true)"
if [[ "$HEALTH_CODE" != "200" ]]; then
  log "health failed code=${HEALTH_CODE}"
  rollback
  die "health check failed after switch; rolled back"
fi
if ! grep -q '"status":"ok"' /tmp/testlig-health.json 2>/dev/null; then
  log "health body not ok"
  rollback
  die "health payload not ok; rolled back"
fi

# Smoke: homepage reachable
HOME_CODE="$(curl -sk -o /dev/null -w '%{http_code}' \
  --resolve "${HEALTH_HOST}:443:127.0.0.1" \
  "https://${HEALTH_HOST}/" || true)"
if [[ "$HOME_CODE" != "200" ]]; then
  log "homepage failed code=${HOME_CODE}"
  rollback
  die "homepage check failed; rolled back"
fi

printf '%s\n' "$SHA" >"${SITE_ROOT}/shared/CURRENT_REVISION"
printf '%s\n' "$RELEASE_NAME" >"${SITE_ROOT}/shared/CURRENT_RELEASE"
chown "$APP_USER:$APP_GROUP" "${SITE_ROOT}/shared/CURRENT_REVISION" "${SITE_ROOT}/shared/CURRENT_RELEASE" || true

# Scheduled jobs (user approved 25.12.2026): nightly report rebuild and the 90-day personal workspace purge.
# The file is rewritten on every successful deploy, so it always matches the live release. It runs through the
# app link, as the app user, with flock so a slow run never overlaps the next one. Missing cron.d only logs.
install_scheduled_jobs() {
  local cron_dir tmp console log_dir
  cron_dir="$(dirname "$CRON_FILE")"
  if [[ ! -d "$cron_dir" ]]; then
    log "scheduled_jobs=skipped (no ${cron_dir})"
    return 0
  fi
  console="cd ${APP_LINK} && ${PHP_BIN} bin/console"
  log_dir="${SHARED_DIR}/var/log"
  tmp="$(mktemp "${cron_dir}/.testlig.XXXXXX")" || { log "scheduled_jobs=failed (mktemp)"; return 0; }
  cat >"$tmp" <<CRON
# Managed by testlig release-deploy.sh. Do not edit by hand; the next deploy overwrites this file.
SHELL=/bin/bash
PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
15 3 * * * ${APP_USER} flock -n /tmp/testlig-reports-rebuild.lock bash -c '${console} app:reports:rebuild --env=prod --no-interaction' >>${log_dir}/cron-reports-rebuild.log 2>&1
45 3 * * * ${APP_USER} flock -n /tmp/testlig-personal-workspace-purge.lock bash -c '${console} app:personal-workspace:purge --apply --env=prod --no-interaction' >>${log_dir}/cron-personal-workspace-purge.log 2>&1
10 4 * * * ${APP_USER} flock -n /tmp/testlig-db-backup.lock bash -c 'BACKUP_LOCAL_DIR=${SHARED_DIR}/var/backups ${console} app:backup:database --env=prod --no-interaction' >>${log_dir}/cron-db-backup.log 2>&1
40 4 1 * * ${APP_USER} flock -n /tmp/testlig-db-backup-verify.lock bash -c '${console} app:backup:verify --env=prod --no-interaction' >>${log_dir}/cron-db-backup-verify.log 2>&1
40 8 * * * ${APP_USER} flock -n /tmp/testlig-email-digest.lock bash -c '${console} app:notifications:email-digest --env=prod --no-interaction' >>${log_dir}/cron-email-digest.log 2>&1
30 7 * * * ${APP_USER} flock -n /tmp/testlig-ops-health.lock bash -c 'BACKUP_LOCAL_DIR=${SHARED_DIR}/var/backups ${console} app:ops:health-check --notify --env=prod --no-interaction' >>${log_dir}/cron-ops-health.log 2>&1
20 3 * * * ${APP_USER} flock -n /tmp/testlig-guest-exam-purge.lock bash -c '${console} app:guest-exam:purge --env=prod --no-interaction' >>${log_dir}/cron-guest-exam-purge.log 2>&1
10 9 * * * ${APP_USER} flock -n /tmp/testlig-trial-remind.lock bash -c '${console} app:trial:remind --env=prod --no-interaction' >>${log_dir}/cron-trial-remind.log 2>&1
10 9 * * 1 ${APP_USER} flock -n /tmp/testlig-parent-weekly.lock bash -c '${console} app:parent:weekly-email --env=prod --no-interaction' >>${log_dir}/cron-parent-weekly.log 2>&1
50 3 * * 0 ${APP_USER} flock -n /tmp/testlig-notification-prune.lock bash -c '${console} app:notifications:prune --env=prod --no-interaction' >>${log_dir}/cron-notification-prune.log 2>&1
CRON
  chmod 0644 "$tmp"
  if mv -f "$tmp" "$CRON_FILE"; then
    log "scheduled_jobs=installed file=${CRON_FILE}"
  else
    rm -f "$tmp"
    log "scheduled_jobs=failed (mv)"
  fi
}
install_scheduled_jobs

log "prune old releases (keep ${KEEP_RELEASES})"
# shellcheck disable=SC2012
ls -1dt "$RELEASES_DIR"/*/ 2>/dev/null | tail -n +"$((KEEP_RELEASES + 1))" | while read -r old; do
  # never delete the live target
  live="$(readlink -f "$APP_LINK" || true)"
  old_abs="$(readlink -f "$old" || true)"
  if [[ -n "$live" && "$old_abs" == "$live" ]]; then
    continue
  fi
  if [[ -n "$PREV_TARGET" && "$old_abs" == "$PREV_TARGET" ]]; then
    # keep immediate previous for one-click rollback
    continue
  fi
  log "removing old release $(basename "$old")"
  rm -rf "$old"
done

log "OK release=${RELEASE_NAME} sha=${SHA}"
cat /tmp/testlig-health.json
printf '\n'
