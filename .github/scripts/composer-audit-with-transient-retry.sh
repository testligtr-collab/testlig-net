#!/usr/bin/env bash
# Run `composer audit --no-interaction` with bounded retries (at most two retries)
# for recognized transient Packagist/CDN gateway or network failures.
# Never ignores unreachable advisories, never retries real vulnerability/abandoned
# findings (exit 1..3), and preserves the failing exit code after retries.
set -u

SLEEP_SECONDS="${COMPOSER_AUDIT_RETRY_SLEEP_SECONDS:-15}"

if ! [[ "${SLEEP_SECONDS}" =~ ^[0-9]+$ ]] || [[ "${SLEEP_SECONDS}" -gt 120 ]]; then
  echo "composer-audit: invalid COMPOSER_AUDIT_RETRY_SLEEP_SECONDS=${SLEEP_SECONDS}" >&2
  exit 2
fi

is_recognized_transient_network_error() {
  local exit_code=$1
  local log_file=$2

  # Composer audit exit 1 = vulnerabilities, 2 = abandoned, 3 = both. Never retry.
  if [[ "${exit_code}" -eq 1 || "${exit_code}" -eq 2 || "${exit_code}" -eq 3 ]]; then
    return 1
  fi

  # Permanent / non-retryable markers win even if a network string also appears.
  if grep -Eiq \
    'Found [0-9]+ security vulnerability|abandoned package|composer\.lock was not found|Could not parse|400 Bad Request|401 Unauthorized|403 Forbidden|404 Not Found' \
    "${log_file}"
  then
    return 1
  fi

  grep -Eiq \
    'could not be downloaded \(HTTP/(2|1\.[01]) (429|500|502|503|504)|HTTP/(2|1\.[01]) (429|500|502|503|504)|Temporary failure resolving|Could not resolve host|Name or service not known|Temporary failure in name resolution|Network is unreachable|Connection timed out|Connection reset by peer|Unable to connect to|Failed to connect to|Operation timed out|Resolving timed out|Empty reply from server|Recv failure|curl: \(6\)|curl: \(7\)|curl: \(28\)|curl: \(52\)|curl: \(56\)' \
    "${log_file}"
}

run_attempt() {
  local log_file=$1
  if [[ -n "${COMPOSER_AUDIT_BIN:-}" ]]; then
    "${COMPOSER_AUDIT_BIN}" 2>&1 | tee "${log_file}"
  else
    composer audit --no-interaction 2>&1 | tee "${log_file}"
  fi
  return "${PIPESTATUS[0]}"
}

LOG1="$(mktemp)"
LOG2="$(mktemp)"
LOG3="$(mktemp)"
trap 'rm -f "${LOG1}" "${LOG2}" "${LOG3}"' EXIT

echo "composer-audit: attempt=1"
run_attempt "${LOG1}"
status=$?

if [[ "${status}" -eq 0 ]]; then
  echo "composer-audit: ok attempts=1"
  exit 0
fi

if ! is_recognized_transient_network_error "${status}" "${LOG1}"; then
  echo "composer-audit: no_retry reason=non_transient_or_finding exit=${status}"
  exit "${status}"
fi

echo "composer-audit: transient_network_error detected; sleep=${SLEEP_SECONDS}s then retry 1/2"
sleep "${SLEEP_SECONDS}"

echo "composer-audit: attempt=2"
run_attempt "${LOG2}"
status=$?

if [[ "${status}" -eq 0 ]]; then
  echo "composer-audit: ok attempts=2"
  exit 0
fi

if ! is_recognized_transient_network_error "${status}" "${LOG2}"; then
  echo "composer-audit: no_retry reason=non_transient_or_finding exit=${status}"
  exit "${status}"
fi

SLEEP_SECOND_RETRY=$((SLEEP_SECONDS * 2))
echo "composer-audit: transient_network_error detected again; sleep=${SLEEP_SECOND_RETRY}s then retry 2/2"
sleep "${SLEEP_SECOND_RETRY}"

echo "composer-audit: attempt=3"
run_attempt "${LOG3}"
status=$?

if [[ "${status}" -eq 0 ]]; then
  echo "composer-audit: ok attempts=3"
  exit 0
fi

echo "composer-audit: failed after retries exit=${status}"
exit "${status}"
