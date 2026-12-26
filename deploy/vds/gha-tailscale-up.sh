#!/usr/bin/env bash
# Joins this GitHub runner to the project's Tailscale network as a short-lived,
# tagged node (tag:ci, ephemeral) so SSH reaches the VDS over Tailscale instead of
# the hosting firewall, which drops GitHub's changing addresses on port 22.
# Reads the OAuth client secret from TS_OAUTH_SECRET and never prints it.
# Opens no SSH connection. The node removes itself shortly after the runner ends.
set -euo pipefail

: "${TS_OAUTH_SECRET:?}"

case "$TS_OAUTH_SECRET" in
  tskey-client-*) ;;
  *)
    printf '%s\n' "ERROR: TS_OAUTH_SECRET must be a Tailscale OAuth client secret" >&2
    exit 1
    ;;
esac

if ! command -v tailscale >/dev/null 2>&1; then
  codename="$(. /etc/os-release && printf '%s' "${VERSION_CODENAME:-}")"
  if ! printf '%s' "$codename" | grep -Eq '^[a-z]+$'; then
    printf '%s\n' "ERROR: unknown Ubuntu codename" >&2
    exit 1
  fi
  curl -fsSL --proto '=https' --max-time 60 \
    "https://pkgs.tailscale.com/stable/ubuntu/${codename}.noarmor.gpg" \
    | sudo tee /usr/share/keyrings/tailscale-archive-keyring.gpg >/dev/null
  curl -fsSL --proto '=https' --max-time 60 \
    "https://pkgs.tailscale.com/stable/ubuntu/${codename}.tailscale-keyring.list" \
    | sudo tee /etc/apt/sources.list.d/tailscale.list >/dev/null
  sudo apt-get update -qq -o Dir::Etc::sourcelist=sources.list.d/tailscale.list \
    -o Dir::Etc::sourceparts=- -o APT::Get::List-Cleanup=0
  sudo DEBIAN_FRONTEND=noninteractive apt-get install -y -qq tailscale >/dev/null
fi

sudo systemctl start tailscaled

key_file="$(mktemp)"
chmod 600 "$key_file"
trap 'rm -f "$key_file"' EXIT
printf '%s?ephemeral=true&preauthorized=true' "$TS_OAUTH_SECRET" > "$key_file"

node_name="gha-${GITHUB_RUN_ID:-local}-${GITHUB_RUN_ATTEMPT:-0}"
node_name="$(printf '%s' "$node_name" | tr -c 'A-Za-z0-9-' '-')"

sudo tailscale up \
  --auth-key="file:${key_file}" \
  --advertise-tags=tag:ci \
  --hostname="$node_name" \
  --accept-routes=false \
  --accept-dns=false \
  --timeout=90s

rm -f "$key_file"
printf '%s\n' "tailscale_joined=yes"
