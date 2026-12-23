#!/usr/bin/env bash
# Checks the minimum S-Mart needs. Exits non-zero if something required is broken.
cd "$(dirname "$0")"
fail=0; ok() { printf '  [ ok ] %s\n' "$*"; }; bad() { printf '  [FAIL] %s\n' "$*"; fail=1; }; warn() { printf '  [warn] %s\n' "$*"; }
curl_k=''; get() { grep -E "^$1=" .env 2>/dev/null | head -1 | cut -d= -f2- | sed 's/[[:space:]]*#.*//'; }
[ -f .env ] || { echo "No .env: run ./setup.sh"; exit 1; }
echo "Config"
for k in SMART_DOMAIN DB_PASSWORD SMART_API_TOKEN DISCORD_BOT_TOKEN DISCORD_APPLICATION_ID DISCORD_PUBLIC_KEY DISCORD_GUILD_ID DEVIN_API_KEY DEVIN_ORG_ID DEVIN_AGENT_TOOL_TOKEN; do
  [ -n "$(get $k)" ] && ok "$k set" || bad "$k is empty"; done
[ -s config/channels.env ] && ok "Discord channels created (config/channels.env)" || bad "no channel IDs: run python3 scripts/discord_bootstrap.py"
echo "Discord"
tok="$(get DISCORD_BOT_TOKEN)"
if [ -n "$tok" ]; then
  code=$(curl -s -o /dev/null -w '%{http_code}' -H "Authorization: Bot $tok" https://discord.com/api/v10/users/@me)
  [ "$code" = 200 ] && ok "bot token accepted" || bad "Discord rejected the bot token (HTTP $code)"
  flags=$(curl -s -H "Authorization: Bot $tok" https://discord.com/api/v10/applications/@me | python3 -c 'import sys,json;print(json.load(sys.stdin).get("flags",0))' 2>/dev/null || echo 0)
  [ $(( ${flags:-0} & ((1<<18)|(1<<19)) )) -ne 0 ] && ok "Message Content Intent enabled" || bad "Message Content Intent is OFF: Developer Portal -> your app -> Bot -> Message Content Intent -> Save"
  code=$(curl -s -o /dev/null -w '%{http_code}' -H "Authorization: Bot $tok" "https://discord.com/api/v10/guilds/$(get DISCORD_GUILD_ID)/channels")
  [ "$code" = 200 ] && ok "bot is in your server" || bad "bot cannot see the server (HTTP $code): was it invited?"
fi
echo "Public site"
d="$(get SMART_DOMAIN)"; [ "$d" = localhost ] && curl_k=-k
for p in privacy_policy.html terms-of-service.html oauth/ebay/callback/ oauth/ebay/declined/; do
  code=$(curl -s $curl_k -m 10 -o /dev/null -w '%{http_code}' "https://$d/$p" || echo 000)
  [ "$code" = 200 ] && ok "https://$d/$p" || bad "https://$d/$p -> HTTP $code (is DNS set and the stack up?)"; done
code=$(curl -s $curl_k -m 10 -H "Authorization: Bearer $(get SMART_API_TOKEN)" -o /dev/null -w '%{http_code}' "https://$d/v1/health" || echo 000)
[ "$code" = 200 ] && ok "inventory API healthy" || bad "inventory API -> HTTP $code"
code=$(curl -s $curl_k -m 10 -o /dev/null -w '%{http_code}' "https://$d/ebay/marketplace-deletion?challenge_code=doctor" || echo 000)
[ "$code" = 200 ] && ok "eBay deletion endpoint answers challenges" || warn "eBay deletion endpoint -> HTTP $code"
echo "eBay"
if [ -n "$(get EBAY_CLIENT_ID)" ] && [ -n "$(get EBAY_CLIENT_SECRET)" ]; then
  host=api.ebay.com; [ "$(get EBAY_ENV)" = sandbox ] && host=api.sandbox.ebay.com
  code=$(curl -s -m 15 -o /dev/null -w '%{http_code}' -u "$(get EBAY_CLIENT_ID):$(get EBAY_CLIENT_SECRET)" -d 'grant_type=client_credentials&scope=https://api.ebay.com/oauth/api_scope' "https://$host/identity/v1/oauth2/token")
  [ "$code" = 200 ] && ok "eBay app keys accepted" || bad "eBay rejected the app keys (HTTP $code)"
  [ -n "$(get EBAY_REFRESH_TOKEN)" ] && ok "eBay account connected" || warn "no EBAY_REFRESH_TOKEN yet: run python3 scripts/ebay_oauth.py"
else warn "eBay not configured yet (fine for a first look)"; fi
exit $fail
