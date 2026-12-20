#!/usr/bin/env python3
"""Get an eBay refresh token and save it to .env (EBAY_REFRESH_TOKEN).

1. Prints a consent URL. Open it, sign in to the eBay account you sell with, click Agree.
2. eBay redirects to https://<your domain>/oauth/ebay/callback/ which shows a code. Paste it here.
Needs EBAY_CLIENT_ID, EBAY_CLIENT_SECRET, EBAY_RUNAME (and EBAY_ENV=sandbox|production) in .env.
"""
import base64
import json
import os
import sys
import urllib.error
import urllib.parse
import urllib.request
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
ENV_FILE = ROOT / ".env"
SCOPES = ["https://api.ebay.com/oauth/api_scope", "https://api.ebay.com/oauth/api_scope/sell.inventory",
          "https://api.ebay.com/oauth/api_scope/sell.account", "https://api.ebay.com/oauth/api_scope/sell.fulfillment",
          "https://api.ebay.com/oauth/api_scope/sell.logistics", "https://api.ebay.com/oauth/api_scope/sell.marketing"]


def read_env() -> dict:
    out = {}
    for line in ENV_FILE.read_text().splitlines() if ENV_FILE.exists() else []:
        if "=" in line and not line.lstrip().startswith("#"):
            k, v = line.split("=", 1)
            out[k.strip()] = v.strip().strip('"')
    return out


def upsert(key: str, value: str) -> None:
    lines = ENV_FILE.read_text().splitlines()
    new = f"{key}={value}"
    for i, line in enumerate(lines):
        if line.startswith(key + "="):
            lines[i] = new
            break
    else:
        lines.append(new)
    ENV_FILE.write_text("\n".join(lines) + "\n")


def main() -> int:
    env = read_env()
    cid, secret, runame = env.get("EBAY_CLIENT_ID"), env.get("EBAY_CLIENT_SECRET"), env.get("EBAY_RUNAME")
    if not (cid and secret and runame):
        sys.exit("Set EBAY_CLIENT_ID, EBAY_CLIENT_SECRET and EBAY_RUNAME in .env first.")
    sandbox = env.get("EBAY_ENV", "production").lower() == "sandbox"
    auth_host, api_host = ("auth.sandbox.ebay.com", "api.sandbox.ebay.com") if sandbox else ("auth.ebay.com", "api.ebay.com")
    scopes = [s.replace("api.ebay.com", api_host) for s in SCOPES]
    url = f"https://{auth_host}/oauth2/authorize?" + urllib.parse.urlencode(
        {"client_id": cid, "response_type": "code", "redirect_uri": runame, "scope": " ".join(scopes)})
    print("\nOpen this URL, sign in and click Agree:\n\n" + url + "\n")
    code = input("Paste the code shown on your callback page: ").strip()
    if not code:
        return 1
    body = urllib.parse.urlencode({"grant_type": "authorization_code", "code": urllib.parse.unquote(code), "redirect_uri": runame}).encode()
    req = urllib.request.Request(f"https://{api_host}/identity/v1/oauth2/token", data=body, method="POST", headers={
        "Content-Type": "application/x-www-form-urlencoded",
        "Authorization": "Basic " + base64.b64encode(f"{cid}:{secret}".encode()).decode()})
    try:
        with urllib.request.urlopen(req, timeout=30) as r:
            token = json.load(r).get("refresh_token", "")
    except urllib.error.HTTPError as e:
        sys.exit(f"eBay rejected the code (HTTP {e.code}): {e.read().decode()[:200]}\nCodes expire in ~5 minutes; run this again.")
    if not token:
        sys.exit("eBay did not return a refresh token.")
    upsert("EBAY_REFRESH_TOKEN", token)
    print("Saved EBAY_REFRESH_TOKEN to .env. You can now run: docker compose --profile sync up -d")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
