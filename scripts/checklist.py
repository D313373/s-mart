#!/usr/bin/env python3
"""Print (and save to SETUP-CHECKLIST.md) every URL and value to enter in Discord, eBay and friends, plus where to
find each credential, with a status marker for what .env already has. Run any time: python3 scripts/checklist.py"""
import os
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent


def load_env() -> dict:
    env = {}
    f = ROOT / ".env"
    for line in f.read_text().splitlines() if f.exists() else []:
        if "=" in line and not line.lstrip().startswith("#"):
            k, v = line.split("=", 1)
            env[k.strip()] = v.split(" #")[0].strip().strip('"')
    return env


def main() -> None:
    e = load_env()
    d = e.get("SMART_DOMAIN", "YOUR_DOMAIN")
    base = f"https://{d}"
    app_id = e.get("DISCORD_APPLICATION_ID", "YOUR_APPLICATION_ID")
    mark = lambda k: "[x]" if e.get(k) else "[ ]"
    invite = f"https://discord.com/oauth2/authorize?client_id={app_id}&scope=bot%20applications.commands&permissions=2252126231317584"
    md = f"""# S-Mart setup checklist for {e.get('BUSINESS_NAME', 'your store')}

`[x]` = already in your `.env`, `[ ]` = still needed. Re-run `python3 scripts/checklist.py` to refresh.
Secrets are never printed here; they live in `.env` (keep it private).

## 1. Discord  (https://discord.com/developers/applications)

Where to find each value (open your application):
- {mark('DISCORD_APPLICATION_ID')} `DISCORD_APPLICATION_ID`: General Information -> Application ID
- {mark('DISCORD_PUBLIC_KEY')} `DISCORD_PUBLIC_KEY`: General Information -> Public Key
- {mark('DISCORD_BOT_TOKEN')} `DISCORD_BOT_TOKEN`: Bot -> Reset Token (shown once: copy it immediately)
- {mark('DISCORD_GUILD_ID')} `DISCORD_GUILD_ID`: in Discord enable User Settings -> Advanced -> Developer Mode, then right-click your server icon -> Copy Server ID

Fields to fill in on the portal:
| Where | Field | Value |
| --- | --- | --- |
| General Information | Interactions Endpoint URL | `{base}/interactions` |
| General Information | Terms of Service URL | `{base}/terms-of-service.html` |
| General Information | Privacy Policy URL | `{base}/privacy_policy.html` |
| Bot | Message Content Intent | switch ON, then Save Changes (cannot be automated) |
| OAuth2 | Redirects | leave empty |

Invite the bot to your server (all permissions preset): {invite}

Save the Interactions Endpoint URL only after the stack is running; Discord tests it when you save.

## 2. AI agent
- {mark('DEVIN_API_KEY')} `DEVIN_API_KEY` and {mark('DEVIN_ORG_ID')} `DEVIN_ORG_ID`: from your Devin account's settings / API access page (the exact menu names are Devin's, not ours).
- `DEVIN_AGENT_TOOL_TOKEN` is generated for you.

## 3. eBay  (https://developer.ebay.com)
Start with the Sandbox keyset (a fake marketplace).
- {mark('EBAY_CLIENT_ID')} `EBAY_CLIENT_ID` = App ID, {mark('EBAY_CLIENT_SECRET')} `EBAY_CLIENT_SECRET` = Cert ID: Application Keys page, under your Sandbox keyset.
- Sandbox test seller: create one in the developer portal (Sandbox / Hubs menu -> test users). You sign in as that user; no real eBay seller account is needed.
- {mark('EBAY_RUNAME')} `EBAY_RUNAME`: Application Keys -> your keyset -> User Tokens -> add an eBay redirect URL, then copy the RuName it shows. Enter:
  | Field | Value |
  | --- | --- |
  | Display title | {e.get('BUSINESS_NAME', 'your store')} |
  | Auth accepted URL | `{base}/oauth/ebay/callback/` |
  | Auth declined URL | `{base}/oauth/ebay/declined/` |
  | Privacy policy URL | `{base}/privacy_policy.html` |
- {mark('EBAY_REFRESH_TOKEN')} `EBAY_REFRESH_TOKEN`: run `python3 scripts/ebay_oauth.py` (needs the stack running), sign in as the test seller, paste the code your callback page shows.
- Production keyset only (Alerts & Notifications -> Marketplace Account Deletion):
  | Field | Value |
  | --- | --- |
  | Endpoint | `{base}/ebay/marketplace-deletion` |
  | Verification token | the value of `EBAY_MARKETPLACE_DELETION_VERIFICATION_TOKEN` in `.env` ({mark('EBAY_MARKETPLACE_DELETION_VERIFICATION_TOKEN')}) |

## 4. Your public pages (generated, served by this stack)
- Privacy policy: {base}/privacy_policy.html
- Terms of service: {base}/terms-of-service.html
- eBay accepted / declined: {base}/oauth/ebay/callback/  and  {base}/oauth/ebay/declined/

## 5. Check everything
Run `./doctor.sh`: it tests each credential and URL and says what to fix.
"""
    (ROOT / "SETUP-CHECKLIST.md").write_text(md, encoding="utf-8")
    print(md)
    print("Saved to SETUP-CHECKLIST.md")


if __name__ == "__main__":
    main()
