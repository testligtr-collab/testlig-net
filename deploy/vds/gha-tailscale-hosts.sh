#!/usr/bin/env bash
# Sends the post-deploy HTTPS checks for testlig.net over Tailscale when the deploy itself used
# Tailscale (see gha-ssh-config.sh). Adds one /etc/hosts line on the throwaway runner only.
# Prints no secret; changes nothing when the Tailscale secrets are absent.
set -euo pipefail

if [ -z "${TS_OAUTH_SECRET:-}" ]; then
  printf '%s\n' "https_route=direct"
  exit 0
fi
: "${VDS_TAILSCALE_HOST:?}"
if ! printf '%s' "$VDS_TAILSCALE_HOST" | grep -Eq '^100\.(6[4-9]|[7-9][0-9]|1[01][0-9]|12[0-7])\.[0-9]{1,3}\.[0-9]{1,3}$'; then
  printf '%s\n' "ERROR: VDS_TAILSCALE_HOST must be a Tailscale 100.64.0.0/10 address" >&2
  exit 1
fi
printf '%s testlig.net www.testlig.net\n' "$VDS_TAILSCALE_HOST" | sudo tee -a /etc/hosts >/dev/null
printf '%s\n' "https_route=tailscale"
