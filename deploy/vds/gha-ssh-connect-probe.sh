#!/usr/bin/env bash
# Connection probe before the single upload. Each attempt only runs `true` on the server:
# it writes no file and changes no service. The upload and activation stay in gha-deploy-once.sh
# and are never retried. Logs only the attempt number and ok|timeout|other.
# No address, hostname, or secret is printed; SSH error text is discarded.
set -uo pipefail

MAX_ATTEMPTS=4
DELAYS=(0 30 60 120)
err_file="$(mktemp)"
trap 'rm -f "$err_file"' EXIT

attempt=1
while [ "$attempt" -le "$MAX_ATTEMPTS" ]; do
  delay="${DELAYS[$((attempt - 1))]}"
  if [ "$delay" -gt 0 ]; then
    sleep "$delay"
  fi

  if ssh -o BatchMode=yes -o ConnectTimeout=20 -o ControlMaster=no -o ControlPath=none testlig-vds true </dev/null >/dev/null 2>"$err_file"; then
    printf 'ssh_probe_attempt=%s result=ok\n' "$attempt"
    exit 0
  fi

  if grep -Eqi 'timed out|timeout' "$err_file"; then
    result=timeout
  else
    result=other
  fi
  printf 'ssh_probe_attempt=%s result=%s\n' "$attempt" "$result"
  attempt=$((attempt + 1))
done

printf '%s\n' 'ssh_probe_result=failed'
if [ -n "${GITHUB_STEP_SUMMARY:-}" ]; then
  printf '%s\n' 'Sunucuya SSH bağlantısı 4 denemede kurulamadı; yükleme yapılmadı.' >> "$GITHUB_STEP_SUMMARY"
fi
exit 1
