#!/usr/bin/env bash
# Ask the hosting firewall (BayiHosting CSF unban tool) to lift a block on this runner's own IPv4,
# then wait for the rule to spread. GitHub runners share IPs with other users, so the firewall may have
# blocked the address for someone else's traffic. One request per deploy, never fails the deploy,
# sends nothing but the runner's public IPv4. Hüseyin approved this on 25.12.2026.
set +e
unban_url="${HOSTING_UNBAN_URL:-https://bayihosting.com.tr/unban.php}"
wait_seconds="${HOSTING_UNBAN_WAIT:-150}"
octet='(0|[1-9][0-9]{0,2})'
ipv4_re="^${octet}\.${octet}\.${octet}\.${octet}$"

raw="$(curl -4fsS --max-time 5 --proto '=https' https://api.ipify.org 2>/dev/null)"
status=$?
raw="${raw%$'\r'}"
runner_ip=""
if [ "$status" -eq 0 ] && [[ "$raw" =~ $ipv4_re ]]; then
  runner_ip="$raw"
  for part in "${BASH_REMATCH[@]:1}"; do
    if [ "$part" -gt 255 ]; then
      runner_ip=""
    fi
  done
fi
if [ -z "$runner_ip" ]; then
  echo "hosting_unban=skipped reason=no_runner_ipv4"
  exit 0
fi

code="$(curl -4sS --max-time 20 --proto '=https' -o /dev/null -w '%{http_code}' --data-urlencode "ipblok=${runner_ip}" "$unban_url" 2>/dev/null)"
case "$code" in
  2??|3??)
    echo "hosting_unban=requested ip=${runner_ip} http=${code} wait=${wait_seconds}s"
    sleep "$wait_seconds"
    ;;
  *)
    echo "hosting_unban=failed ip=${runner_ip} http=${code:-none}"
    ;;
esac
exit 0
