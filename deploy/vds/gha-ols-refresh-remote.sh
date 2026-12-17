#!/usr/bin/env bash
# Refresh OpenLiteSpeed workers for the release that is already current.
# Does not create a release, extract an archive, or change the app symlink.
# Does not run Composer, migrations, cache clear, cache warmup, or package commands.
# Does not read or write env files, groups, ACL, ClamAV, or application data.
# Fixture-only variables are TESTLIG_OLS_REFRESH_ROOT, TESTLIG_OLS_REFRESH_LSWSCTRL,
# TESTLIG_OLS_REFRESH_HEALTH_BODY, TESTLIG_OLS_REFRESH_HOME_HEADERS, and TESTLIG_OLS_REFRESH_SLEEP.
# The workflow must not set them.
set -euo pipefail

root="${TESTLIG_OLS_REFRESH_ROOT:-}"
expected="${EXPECTED_SHA:-}"
if [ -n "$root" ]; then
  site="${root}/home/testlig.net"
  lswsctrl="${TESTLIG_OLS_REFRESH_LSWSCTRL:-${root}/usr/local/lsws/bin/lswsctrl}"
  health_body="${TESTLIG_OLS_REFRESH_HEALTH_BODY:-${root}/health.json}"
  home_headers="${TESTLIG_OLS_REFRESH_HOME_HEADERS:-${root}/home.headers}"
  pause_seconds="${TESTLIG_OLS_REFRESH_SLEEP:-1}"
else
  site="/home/testlig.net"
  lswsctrl="/usr/local/lsws/bin/lswsctrl"
  health_body="/tmp/testlig-health.json"
  home_headers="/tmp/testlig-home.headers"
  pause_seconds=1
fi
app_link="${site}/app"
releases_dir="${site}/releases"
shared_revision="${site}/shared/CURRENT_REVISION"
health_url="${HEALTH_URL:-https://127.0.0.1/health}"
health_host="${HEALTH_HOST:-testlig.net}"

fail() {
  printf 'stop_reason=%s\n' "$1"
  printf 'lswsctrl_called=no\n'
  exit 1
}

read_revision() {
  tr -d '\r\n' <"$1"
}

safe_output() {
  printf '%s' "$1" | tr '\r\n' '  ' | head -c 400
  printf '\n'
}

# One valid X-Testlig-Release header, same rule as the deploy served-release check.
observed_release_from_headers() {
  local file="$1"
  local count=0
  local value=""
  local line=""
  local lower=""
  if [ ! -f "$file" ] || [ ! -r "$file" ]; then
    printf ''
    return 0
  fi
  while IFS= read -r line || [ -n "$line" ]; do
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
  done <"$file"
  if [ "$count" -eq 1 ] && printf '%s' "$value" | grep -Eq '^[0-9a-f]{40}$'; then
    printf '%s' "$value"
    return 0
  fi
  printf ''
}

if ! printf '%s' "$expected" | grep -Eq '^[0-9a-f]{40}$'; then
  fail sha_invalid
fi
if [ ! -L "$app_link" ]; then
  fail not_symlink
fi
target="$(readlink -f "$app_link" 2>/dev/null || true)"
case "$target" in
  "$releases_dir"/*) ;;
  *) fail target_outside_releases ;;
esac
if [ ! -d "$target" ]; then
  fail target_outside_releases
fi
release_revision_file="${target}/REVISION"
if [ ! -f "$release_revision_file" ] || [ ! -r "$release_revision_file" ]; then
  fail revision_unreadable
fi
if [ ! -f "$shared_revision" ] || [ ! -r "$shared_revision" ]; then
  fail revision_unreadable
fi
release_revision="$(read_revision "$release_revision_file")"
shared_value="$(read_revision "$shared_revision")"
if [ "$release_revision" != "$expected" ] || [ "$shared_value" != "$expected" ]; then
  fail revision_mismatch
fi
if [ ! -x "$lswsctrl" ] || [ ! -f "$lswsctrl" ]; then
  fail lswsctrl_missing
fi
if ! command -v curl >/dev/null 2>&1 || ! command -v readlink >/dev/null 2>&1; then
  fail command_missing
fi

# Single match helper: prints matching PIDs (one per line). Match logic lives only here.
each_matching_site_lsphp() {
  local expected_uid="$1"
  local pid_dir pid comm status_line uid_field cwd_real cmdline
  shopt -s nullglob
  for pid_dir in /proc/[0-9]*; do
    pid="$(basename "$pid_dir")"
    [ -r "$pid_dir/comm" ] || continue
    comm="$(tr -d '\0\r\n' <"$pid_dir/comm" 2>/dev/null || true)"
    [ "$comm" = "lsphp" ] || continue
    [ -r "$pid_dir/status" ] || continue
    status_line="$(grep -E '^Uid:' "$pid_dir/status" 2>/dev/null || true)"
    uid_field="$(printf '%s' "$status_line" | awk '{print $2}')"
    [ "$uid_field" = "$expected_uid" ] || continue
    cwd_real="$(readlink -f "$pid_dir/cwd" 2>/dev/null || true)"
    cmdline="$(tr '\0' ' ' <"$pid_dir/cmdline" 2>/dev/null || true)"
    case "$cwd_real" in
      "$site"/releases/*|"$site"/app|"$site"/app/*) ;;
      *)
        case "$cmdline" in
          *"$site"*) ;;
          *) continue ;;
        esac
        ;;
    esac
    printf '%s\n' "$pid"
  done
}

# Inventory every lsphp (any uid) before recycle so unmatched cases are diagnosable.
log_lsphp_inventory() {
  local seen=0 pid_dir pid comm status_line uid_field ppid_field cwd_real cmdline cmd_trim
  shopt -s nullglob
  for pid_dir in /proc/[0-9]*; do
    pid="$(basename "$pid_dir")"
    [ -r "$pid_dir/comm" ] || continue
    comm="$(tr -d '\0\r\n' <"$pid_dir/comm" 2>/dev/null || true)"
    [ "$comm" = "lsphp" ] || continue
    uid_field="?"
    ppid_field="?"
    if [ -r "$pid_dir/status" ]; then
      status_line="$(grep -E '^Uid:' "$pid_dir/status" 2>/dev/null || true)"
      uid_field="$(printf '%s' "$status_line" | awk '{print $2}')"
      [ -n "$uid_field" ] || uid_field="?"
      status_line="$(grep -E '^PPid:' "$pid_dir/status" 2>/dev/null || true)"
      ppid_field="$(printf '%s' "$status_line" | awk '{print $2}')"
      [ -n "$ppid_field" ] || ppid_field="?"
    fi
    cwd_real="$(readlink -f "$pid_dir/cwd" 2>/dev/null || true)"
    [ -n "$cwd_real" ] || cwd_real="-"
    cmdline="$(tr '\0' ' ' <"$pid_dir/cmdline" 2>/dev/null || true)"
    cmdline="$(printf '%s' "$cmdline" | tr -d '\r\n')"
    cmd_trim="${cmdline:0:120}"
    printf 'lsphp_seen pid=%s uid=%s ppid=%s cwd=%s cmd=%s\n' "$pid" "$uid_field" "$ppid_field" "$cwd_real" "$cmd_trim"
    seen=$((seen + 1))
    if [ "$seen" -ge 30 ]; then
      break
    fi
  done
  printf 'lsphp_seen_logged=%s\n' "$seen"
}

recycle_site_lsphp() {
  local app_user="${APP_USER:-testl3865}"
  local uid="" pid
  local matched=0 term_ok=0 term_fail=0 kill_ok=0 kill_fail=0
  local -a pids=()
  if [ -n "${TESTLIG_OLS_REFRESH_LSWS_LOG:-}" ]; then
    printf 'lsphp-recycle\n' >>"$TESTLIG_OLS_REFRESH_LSWS_LOG"
  fi
  if ! uid="$(id -u "$app_user" 2>/dev/null)" || ! printf '%s' "$uid" | grep -Eq '^[0-9]+$'; then
    # Isolated PHPUnit fixtures use TESTLIG_OLS_REFRESH_ROOT and have no APP_USER account.
    if [ -n "$root" ]; then
      printf 'lsphp_recycle_uid=fixture\n'
      printf 'lsphp_seen_logged=0\n'
      printf 'lsphp_recycle_matched=0\n'
      printf 'lsphp_recycle=no_match\n'
      printf 'lsphp_recycle_term_ok=0\n'
      printf 'lsphp_recycle_term_fail=0\n'
      printf 'lsphp_recycle_kill_ok=0\n'
      printf 'lsphp_recycle_kill_fail=0\n'
      printf 'lsphp_recycle=done\n'
      return 0
    fi
    printf 'lsphp_recycle=uid_lookup_failed\n'
    return 1
  fi
  printf 'lsphp_recycle_uid=%s\n' "$uid"
  log_lsphp_inventory
  while IFS= read -r pid || [ -n "${pid:-}" ]; do
    [ -n "${pid:-}" ] || continue
    pids+=("$pid")
  done < <(each_matching_site_lsphp "$uid")
  matched=${#pids[@]}
  printf 'lsphp_recycle_matched=%s\n' "$matched"
  if [ "$matched" -eq 0 ]; then
    printf 'lsphp_recycle=no_match\n'
  fi
  for pid in "${pids[@]}"; do
    if kill -TERM "$pid" 2>/dev/null; then
      term_ok=$((term_ok + 1))
    else
      term_fail=$((term_fail + 1))
    fi
  done
  printf 'lsphp_recycle_term_ok=%s\n' "$term_ok"
  printf 'lsphp_recycle_term_fail=%s\n' "$term_fail"
  sleep "$pause_seconds"
  for pid in "${pids[@]}"; do
    [ -d "/proc/${pid}" ] || continue
    if kill -KILL "$pid" 2>/dev/null; then
      kill_ok=$((kill_ok + 1))
    else
      kill_fail=$((kill_fail + 1))
    fi
  done
  printf 'lsphp_recycle_kill_ok=%s\n' "$kill_ok"
  printf 'lsphp_recycle_kill_fail=%s\n' "$kill_fail"
  printf 'lsphp_recycle=done\n'
  return 0
}

observe_home_release() {
  local headers_file="$1"
  local code
  code="$(curl -sk --max-time 15 -D "$headers_file" -o /dev/null -w '%{http_code}' \
    --resolve "${health_host}:443:127.0.0.1" \
    "https://${health_host}/" || true)"
  printf '%s' "$code"
}

release_before="$(basename "$target")"
printf 'release_before=%s\n' "$release_before"
printf 'revision_before=%s\n' "$release_revision"

set +e
restart_output="$("$lswsctrl" restart 2>&1)"
restart_status=$?
set -e
printf 'lswsctrl_restart_status=%s\n' "$restart_status"
printf 'lswsctrl_restart_output='
safe_output "$restart_output"
sleep "$pause_seconds"

start_status=0
need_hard_recycle=0
if [ "$restart_status" -ne 0 ]; then
  need_hard_recycle=1
else
  early_home_code="$(observe_home_release "$home_headers")"
  early_observed="$(observed_release_from_headers "$home_headers")"
  printf 'restart_home_status=%s\n' "$early_home_code"
  printf 'restart_observed_release=%s\n' "$early_observed"
  if [ "$early_home_code" != "200" ] || [ "$early_observed" != "$expected" ]; then
    need_hard_recycle=1
  fi
fi

if [ "$need_hard_recycle" -eq 1 ]; then
  set +e
  stop_output="$("$lswsctrl" stop 2>&1)"
  stop_status=$?
  set -e
  printf 'lswsctrl_stop_status=%s\n' "$stop_status"
  printf 'lswsctrl_stop_output='
  safe_output "$stop_output"
  sleep "$pause_seconds"
  recycle_site_lsphp || printf 'lsphp_recycle=failed\n'

  set +e
  start_output="$("$lswsctrl" start 2>&1)"
  start_status=$?
  set -e
  printf 'lswsctrl_start_status=%s\n' "$start_status"
  printf 'lswsctrl_start_output='
  safe_output "$start_output"
  sleep "$pause_seconds"
fi

target_after="$(readlink -f "$app_link" 2>/dev/null || true)"
release_after="$(basename "$target_after")"
release_revision_after=""
shared_after=""
if [ -f "$release_revision_file" ] && [ -r "$release_revision_file" ]; then
  release_revision_after="$(read_revision "$release_revision_file")"
fi
if [ -f "$shared_revision" ] && [ -r "$shared_revision" ]; then
  shared_after="$(read_revision "$shared_revision")"
fi
printf 'release_after=%s\n' "$release_after"
printf 'revision_after=%s\n' "$release_revision_after"
if [ "$target_after" != "$target" ] || [ "$release_after" != "$release_before" ] || [ "$release_revision_after" != "$expected" ] || [ "$shared_after" != "$expected" ]; then
  printf 'release_identity_unchanged=no\n'
  exit 1
fi
printf 'release_identity_unchanged=yes\n'

if [ "$restart_status" -ne 0 ] && [ "$start_status" -ne 0 ]; then
  printf 'stop_reason=start_failed\n'
  exit 1
fi

health_code="$(curl -sk --max-time 15 -o "$health_body" -w '%{http_code}' \
  --resolve "${health_host}:443:127.0.0.1" \
  -H "Host: ${health_host}" \
  "$health_url" || true)"
printf 'local_health_status=%s\n' "$health_code"
if [ "$health_code" != "200" ]; then
  printf 'stop_reason=health_status\n'
  exit 1
fi
if ! grep -q '"status":"ok"' "$health_body" 2>/dev/null; then
  printf 'stop_reason=health_body\n'
  exit 1
fi

home_code="$(curl -sk --max-time 15 -D "$home_headers" -o /dev/null -w '%{http_code}' \
  --resolve "${health_host}:443:127.0.0.1" \
  "https://${health_host}/" || true)"
printf 'local_home_status=%s\n' "$home_code"
if [ "$home_code" != "200" ]; then
  printf 'stop_reason=home_status\n'
  exit 1
fi

observed_release_after="$(observed_release_from_headers "$home_headers")"
printf 'observed_release_after=%s\n' "$observed_release_after"
if [ "$observed_release_after" != "$expected" ]; then
  printf 'stop_reason=release_not_served\n'
  exit 1
fi

target_final="$(readlink -f "$app_link" 2>/dev/null || true)"
if [ "$target_final" != "$target" ]; then
  printf 'release_identity_unchanged=no\n'
  exit 1
fi
printf 'result=refreshed\n'
