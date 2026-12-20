#!/usr/bin/env python3
"""Generate the public pages Discord and eBay ask for (privacy policy, terms, OAuth landing pages) into ./site.

Reads SMART_DOMAIN, BUSINESS_NAME and CONTACT_EMAIL from .env (or the environment). Served by Caddy over HTTPS.
These are starting-point templates, not legal advice: review them (and have a lawyer do so for production use).
"""
import html
import os
from datetime import date
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent


def load_env() -> dict:
    env = dict(os.environ)
    f = ROOT / ".env"
    if f.exists():
        for line in f.read_text().splitlines():
            if "=" in line and not line.lstrip().startswith("#"):
                k, v = line.split("=", 1)
                env.setdefault(k.strip(), v.strip().strip('"'))
    return env


def main() -> None:
    e = load_env()
    domain, biz, mail = e.get("SMART_DOMAIN", "localhost"), e.get("BUSINESS_NAME", "My Store"), e.get("CONTACT_EMAIL", "you@example.com")
    today = date.today().isoformat()
    h = {k: html.escape(v) for k, v in {"domain": domain, "biz": biz, "mail": mail}.items()}
    privacy_md = f"""# Privacy Policy - {biz}

Last updated: {today}

{biz} ("we") operates an inventory and listing assistant at https://{domain}. This policy describes what that software does with data.

## What we collect
- Business data: inventory, prices, photos you upload, and marketplace listing data (for example eBay listings you manage).
- Marketplace order data needed to fulfil sales (order identifiers, and the buyer's marketplace username).
- Discord messages and attachments you post in the channels our bot is installed in, used to create and edit listings.

## What we do not do
We do not sell personal data. We store buyer information only as long as needed to fulfil an order and honour marketplace
requirements. When eBay notifies us that a user deleted their account, we remove the matching stored identifiers.

## Third parties
Data is processed by the services you connect: Discord, eBay, your web store, and AI model providers used for listing drafts.

## Contact
Questions or deletion requests: {mail}
"""
    terms_md = f"""# Terms of Service - {biz}

Last updated: {today}

By adding the {biz} bot to a Discord server or connecting a marketplace account you agree to these terms.

1. The service is provided "as is", without warranty. You are responsible for the listings you approve and publish.
2. Staff approval is required before anything is published; review every draft before approving.
3. You must comply with the terms of Discord, eBay and any web store you connect.
4. We may suspend access that abuses the service or violates those platform rules.
5. Contact: {mail}
"""
    page = lambda title, body: f"<!doctype html><html lang=\"en\"><head><meta charset=\"utf-8\"><title>{title}</title><meta name=\"viewport\" content=\"width=device-width,initial-scale=1\"><style>body{{font:16px/1.5 system-ui;max-width:42rem;margin:3rem auto;padding:0 1rem}}</style></head><body>{body}</body></html>\n"
    def md_to_html(md: str) -> str:
        out, in_list = [], False
        for line in md.splitlines():
            if line.startswith("- "):
                if not in_list: out.append("<ul>"); in_list = True
                out.append(f"<li>{html.escape(line[2:])}</li>"); continue
            if in_list: out.append("</ul>"); in_list = False
            if line.startswith("## "): out.append(f"<h2>{html.escape(line[3:])}</h2>")
            elif line.startswith("# "): out.append(f"<h1>{html.escape(line[2:])}</h1>")
            elif line.strip(): out.append(f"<p>{html.escape(line)}</p>")
        if in_list: out.append("</ul>")
        return "\n".join(out)
    site = ROOT / "site"
    files = {
        "privacy-policy.md": privacy_md, "terms-of-service.md": terms_md,
        "privacy_policy.html": page(f"Privacy Policy - {h['biz']}", md_to_html(privacy_md)),
        "terms-of-service.html": page(f"Terms of Service - {h['biz']}", md_to_html(terms_md)),
        "oauth/ebay/callback/index.html": page("eBay authorization received",
            "<h1>eBay authorization received</h1><p>You can close this tab and return to the setup terminal. "
            "If asked, paste this code:</p><pre id=\"c\"></pre><script>var p=new URLSearchParams(location.search);"
            "document.getElementById('c').textContent=p.get('code')||'(no code in URL)';</script>"),
        "oauth/ebay/declined/index.html": page("eBay authorization declined",
            "<h1>Authorization declined</h1><p>No access was granted. Re-run the eBay step of setup to try again.</p>"),
        "index.html": page(h["biz"], f"<h1>{h['biz']}</h1><p>Operated with S-Mart. <a href=\"/privacy_policy.html\">Privacy</a> - <a href=\"/terms-of-service.html\">Terms</a></p>"),
    }
    for rel, content in files.items():
        p = site / rel
        p.parent.mkdir(parents=True, exist_ok=True)
        p.write_text(content, encoding="utf-8")
    print(f"Generated {len(files)} files in site/ for https://{domain}")
    print(f"  Privacy:  https://{domain}/privacy_policy.html\n  Terms:    https://{domain}/terms-of-service.html")
    print(f"  eBay accepted URL: https://{domain}/oauth/ebay/callback/\n  eBay declined URL: https://{domain}/oauth/ebay/declined/")


if __name__ == "__main__":
    main()
