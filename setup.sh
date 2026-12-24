#!/usr/bin/env bash
# Guided S-Mart setup. Safe to re-run: existing .env values are kept as defaults.
set -euo pipefail
cd "$(dirname "$0")"
bold() { printf '\033[1m%s\033[0m\n' "$*"; }
need() { command -v "$1" >/dev/null 2>&1 || { echo "Missing required tool: $1 ($2)"; exit 1; }; }
need docker "https://docs.docker.com/get-docker/"; need python3 "python 3.9+"; need openssl "openssl"
docker compose version >/dev/null 2>&1 || { echo "Docker Compose v2 is required."; exit 1; }
docker info &>/dev/null || { echo "Docker is installed but its engine is not running. Start Docker Desktop, or run: colima start"; exit 1; }

[ -f .env ] || cp .env.example .env
chmod 600 .env
get() { grep -E "^$1=" .env | head -1 | cut -d= -f2- | sed 's/[[:space:]]*#.*//' || true; }
set_kv() { local k="$1" v="$2"; if grep -qE "^$k=" .env; then python3 - "$k" "$v" <<'PY'
import sys,re
k,v=sys.argv[1],sys.argv[2]; p=open('.env').read().splitlines()
open('.env','w').write("\n".join((f"{k}={v}" if l.startswith(k+"=") else l) for l in p)+"\n")
PY
else echo "$k=$v" >> .env; fi; }
ask() { # ask VAR "prompt" [secret]
  local cur; cur="$(get "$1")"; local shown="$cur"; [ "${3:-}" = secret ] && [ -n "$cur" ] && shown="(keep current)"
  local ans; if [ "${3:-}" = secret ]; then read -r -s -p "$2 [${shown}]: " ans; echo; else read -r -p "$2 [${shown}]: " ans; fi
  [ -n "$ans" ] && set_kv "$1" "$ans" || true
}
gen() { [ -n "$(get "$1")" ] || set_kv "$1" "$(openssl rand -hex "${2:-24}")"; }

bold "1/5  Your site"
echo "Discord and eBay need public HTTPS URLs for your privacy policy, terms and OAuth pages."
echo
echo "  1) I have a domain pointing at this machine (ports 80/443 open)   - permanent, best for real use"
echo "  2) I do NOT have a domain: use a free Cloudflare tunnel            - EXPERIMENTAL, may be rejected by Discord/eBay;"
echo "     the URL changes whenever the tunnel restarts, so update Discord/eBay if it does"
read -r -p "Choose 1 or 2 [1]: " mode; mode="${mode:-1}"
ask BUSINESS_NAME "Business name"
ask CONTACT_EMAIL "Contact email"
if [ "$mode" = 1 ]; then
  ask SMART_DOMAIN "Domain (e.g. smart.example.com)"
  set_kv SMART_SITE_ADDRESS "$(get SMART_DOMAIN)"
else
  set_kv SMART_SITE_ADDRESS ":80"
  echo "Starting the tunnel to get your public URL (needs internet)..."
  [ -n "$(get DB_PASSWORD)" ] || set_kv DB_PASSWORD "$(openssl rand -hex 18)"
  [ -n "$(get SMART_API_TOKEN)" ] || set_kv SMART_API_TOKEN "$(openssl rand -hex 24)"
  mkdir -p config; [ -f config/channels.env ] || : > config/channels.env
  docker compose --profile tunnel up -d caddy tunnel &>/dev/null
  url=""; for _ in $(seq 1 45); do
    url="$(docker compose logs tunnel 2>&1 | grep -oE 'https://[a-z0-9-]+\.trycloudflare\.com' | tail -1 || true)"; [ -n "$url" ] && break; sleep 2; done
  [ -n "$url" ] || { echo "Could not get a tunnel URL. Check: docker compose logs tunnel"; exit 1; }
  set_kv SMART_DOMAIN "${url#https://}"
  echo "Waiting for the URL to become reachable (can take up to a couple of minutes)..."
  reachable=0
  for _ in $(seq 1 90); do [ "$(curl -s -m 5 -o /dev/null -w '%{http_code}' "$url/" || true)" != 000 ] && { reachable=1; break; }; sleep 2; done
  [ "$reachable" = 1 ] || echo "WARNING: $url is not reachable from here yet. Quick-tunnel DNS can lag, or your network may block it. The rest of setup continues, but Discord/eBay cannot use this URL until it resolves (test with: curl -I $url). If it never does, use option 1 with a real domain."
  echo "Your public URL: $url"
fi

set_kv DEVIN_AGENT_PUBLIC_BASE "https://$(get SMART_DOMAIN)/agent-api"
bold "2/5  Generating internal secrets"
gen DB_PASSWORD 18; gen DEVIN_AGENT_TOOL_TOKEN 24; gen SMART_API_TOKEN 24; gen DISCORD_CHANNEL_BEARER 24; gen EBAY_MARKETPLACE_DELETION_VERIFICATION_TOKEN 24
set_kv EBAY_MARKETPLACE_DELETION_ENDPOINT "https://$(get SMART_DOMAIN)/ebay/marketplace-deletion"
echo "done"

bold "3/5  Public pages"
python3 scripts/gen_pages.py
echo
echo "Use these URLs in the Discord Developer Portal (General Information -> Terms of Service / Privacy Policy)."

bold "4/5  Discord"
cat <<'TXT'
1. https://discord.com/developers/applications -> New Application. Copy the Application ID and Public Key.
2. Bot tab -> Reset Token -> copy it. Switch ON "Message Content Intent" and Save (Discord does not allow this to be automated).
3. After you enter the Application ID below, this script prints a ready-made invite link with every permission preset.
4. In Discord: User Settings -> Advanced -> Developer Mode, then right-click your server -> Copy Server ID.
5. After the stack is up, set "Interactions Endpoint URL" to https://<your domain>/interactions
TXT
ask DISCORD_APPLICATION_ID "Application ID"; ask DISCORD_PUBLIC_KEY "Public Key"; ask DISCORD_BOT_TOKEN "Bot token" secret
[ -z "$(get DISCORD_APPLICATION_ID)" ] || echo "Invite your bot (all permissions preset): https://discord.com/oauth2/authorize?client_id=$(get DISCORD_APPLICATION_ID)&scope=bot%20applications.commands&permissions=2252126231317584"
ask DISCORD_GUILD_ID "Server (guild) ID (after inviting the bot)"
ask DEVIN_API_KEY "AI agent key (DEVIN_API_KEY)" secret; ask DEVIN_ORG_ID "AI agent organisation ID (DEVIN_ORG_ID)"
mkdir -p config
if [ -n "$(get DISCORD_BOT_TOKEN)" ] && [ -n "$(get DISCORD_GUILD_ID)" ]; then
  python3 scripts/discord_bootstrap.py
else
  echo "Skipping channel creation (no bot token yet). Re-run ./setup.sh later."; : > config/channels.env
fi
[ -f config/channels.env ] || : > config/channels.env

bold "5/5  eBay (optional now; needed for live listings and orders)"
cat <<TXT
You can skip this and add it later by re-running ./setup.sh. Everything except the eBay sync works without it.

A. Developer account + keys: https://developer.ebay.com -> sign in or register -> Application Keys.
   Create a keyset. Start with the SANDBOX keyset (fake marketplace, no real listings).
   Copy the App ID (Client ID) and Cert ID (Client Secret).
B. Sandbox test seller (you do NOT need a real eBay seller account for sandbox):
   Developer portal -> Hubs/Sandbox -> Create a test user (seller). Remember its username and password.
   You sign in as THIS user in step D.
C. Redirect URL (gives you a RuName): on the same Application Keys page click "User Tokens" for the keyset, then
   "Add eBay Redirect URL" (wording may differ), and enter:
     Display title      : $(get BUSINESS_NAME)
     Auth accepted URL  : https://$(get SMART_DOMAIN)/oauth/ebay/callback/
     Auth declined URL  : https://$(get SMART_DOMAIN)/oauth/ebay/declined/
     Privacy policy URL : https://$(get SMART_DOMAIN)/privacy_policy.html
   Save. eBay shows a RuName (a long string): copy it.
D. Sign-in (below): open the link, sign in as the sandbox test seller, click Agree, copy the code shown on your page.
E. Production only: Alerts & Notifications -> Marketplace Account Deletion, enter
     Endpoint           : https://$(get SMART_DOMAIN)/ebay/marketplace-deletion
     Verification token : the value of EBAY_MARKETPLACE_DELETION_VERIFICATION_TOKEN in .env
TXT
read -r -p "Set up eBay now? [y/N]: " do_ebay
if [ "${do_ebay:-N}" = y ] || [ "${do_ebay:-N}" = Y ]; then
  ask EBAY_ENV "eBay environment (sandbox/production)"; ask EBAY_CLIENT_ID "eBay Client ID (App ID)"; ask EBAY_CLIENT_SECRET "eBay Client Secret (Cert ID)" secret; ask EBAY_RUNAME "eBay RuName"
  if [ -n "$(get EBAY_CLIENT_ID)" ] && [ -n "$(get EBAY_RUNAME)" ]; then
    echo "The sign-in page needs your site running. Start it first if it is not: docker compose up -d"
    read -r -p "Run the eBay sign-in now? [y/N]: " go
    if [ "${go:-N}" = y ] || [ "${go:-N}" = Y ]; then python3 scripts/ebay_oauth.py || echo "Sign-in did not finish; re-run: python3 scripts/ebay_oauth.py"; fi
  fi
fi

bold "Your checklist (every URL to paste and where to find each token)"
python3 scripts/checklist.py | sed -n "1,200p"

bold "Next"
cat <<'TXT'
  docker compose up -d --build        # start the stack (add --profile tunnel if you chose the tunnel)
  ./doctor.sh                         # check every credential and URL
  python3 scripts/ebay_oauth.py       # one-time eBay sign-in (needs the stack up for the callback page)
  docker compose --profile sync up -d # start eBay sync once the refresh token is saved
TXT
