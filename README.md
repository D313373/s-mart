# S-Mart

Run an online store's inventory from Discord. Photograph an item, post it in a channel, and an AI agent drafts the
listing; a human approves; S-Mart publishes it to eBay, keeps stock and prices in sync with your web store, and
files orders and buyer questions where your team already talks.

The inventory database is the source of truth. Discord is the interface. Marketplaces and web stores are adapters.

## What you can do from Discord

Everything below runs in your Discord server; the inventory database stays the source of truth.

- **Intake from photos:** post photos and notes in `#intake`. The bot opens a thread per item, an AI agent reads the photos, and you
  fix anything in the thread with `field:value` lines or buttons. Duplicate photos are caught.
- **Review and publish:** ready drafts land in `#listings`; a staff click approves and publishes, nothing goes live automatically.
- **Edit inventory and listings directly:** `/stock` shows live inventory; `/listing`, `/edit` or `/modify` opens a thread for one
  item where you check it out, change fields (title, price, quantity, status, description, condition, category, item specifics)
  and save. Changes write the **database first, then the live eBay listing**. One staff member edits a listing at a time.
- **Agent-proposed changes need a human:** edits the AI suggests, and anything touching money or public content, appear in
  `#approvals` for a staff decision.
- **eBay messaging:** buyer questions and best offers are pulled in, answered or drafted by the agent, and routed to staff for
  approval before anything is sent; `/escalate` hands a buyer problem to a human.
- **Order tracking:** new eBay sales and unmatched order lines post to `#orders-cs`, stock quantities and statuses update from
  the sales, and items awaiting shipment are flagged on the stock board until eBay shows them fulfilled.
- **Computer repairs by service tag:** the `#repairs` forum tracks one machine per post. Start a post with a photo of the
  BIOS screen or bottom label (or put `ST: <tag>` in the title) and the bot reads the service tag with the vision model, opens
  the case and posts the manufacturer support, driver and manual links. Diagnosis and troubleshooting notes, needed parts with
  order/tracking details, status tags and photos all live on the post's card, which updates itself. Ask in the thread for live
  eBay listings for a part number, cheapest first. `/repair open` and `/repair retag` manage cases directly; closing a case
  sends the unit to `#intake` with its photos and repair history ("brand new SSD", "fans replaced") so the listing draft
  mentions them. The agent never invents part numbers: unverified ones are marked unconfirmed, and buying is always left to a
  human with the listing link.
- **Health at a glance:** `/status` summarizes services, inventory, approvals and alerts; failures post to `#agent-alerts`.

Stock and prices also sync to a web store (Hostinger today), including photos and collections.

## Screenshots

Real Discord channels from the deployment this was extracted from (personal details redacted).

**Photo intake.** Post photos in `#intake`; the bot opens a thread per item, drafts a listing and waits for a human thumbs-up.
![Photo intake thread](screenshots/intake-thread.png)

**Inventory and listing edits.** The live stock board, and a listing thread with its photos and a Checkout button for editing.
![Stock board and listing edit thread](screenshots/inventory-listing-edit.png)

**Orders and stock lookups.** `/stock` in `#orders-cs`, plus a buyer question answered by the agent.
![Orders channel](screenshots/orders-cs.png)

**eBay buyer messages.** Each conversation is a thread with reply controls: send a draft, reply, escalate to `#approvals`, or mark resolved.
![eBay buyer messages](screenshots/buyer-messages.png)

> **Status: alpha, extracted from a production deployment.** It runs a real store today, but this packaged,
> self-hostable form has not yet been run end to end by anyone but its author. See [Status](#status-and-known-gaps).

## How it works

```
 Discord (intake -> listings -> inventory -> approvals -> orders)
        |                      
   gateway + agent  ---->  inventory API (PHP)  ---->  MariaDB
        |                        ^
   intake worker                 |
 (photos -> draft listings)      |
                          sync worker (Python, every 10 min)
                          |-- eBay: import listings, orders, quantities, best offers
                          `-- web store: products, prices, stock, photos, categories (Hostinger today)
```

| Folder | What it is |
| --- | --- |
| `api/` | Inventory API (PHP + MariaDB schema), media uploads, eBay account-deletion endpoint, web-store publisher |
| `discord/` | Discord gateway, AI agent tools, and the photo-intake worker |
| `sync/` | Scheduled eBay and web-store reconciliation (Python) |
| `scripts/` | Setup helpers: Discord channel bootstrap, page generator, eBay OAuth |
| `docker/`, `docker-compose.yml`, `Caddyfile` | One-command stack with automatic HTTPS |

## Quick start

You need: Docker with Compose v2 (and a running engine), a Discord account, and optionally an eBay developer account.
A domain is **not** required to try it: `setup.sh` can give you a free HTTPS URL through a Cloudflare tunnel.

```bash
git clone <this repo> s-mart && cd s-mart
./setup.sh              # guided: generates secrets, public pages, creates your Discord channels
docker compose up -d --build        # if you chose the tunnel: docker compose --profile tunnel up -d --build
./doctor.sh             # checks every credential and URL, tells you what is wrong
```

`setup.sh` walks you through the Discord developer portal, generates the privacy policy, terms of service and eBay OAuth
pages (served by Caddy at your domain, which Discord and eBay require), and creates a channel set in your server,
writing the IDs to `config/channels.env` so you never copy a channel ID by hand.

### Minimum `.env`

| Needed for | Variables |
| --- | --- |
| Site + HTTPS | `SMART_DOMAIN`, `BUSINESS_NAME`, `CONTACT_EMAIL` |
| Discord | `DISCORD_BOT_TOKEN`, `DISCORD_APPLICATION_ID`, `DISCORD_PUBLIC_KEY`, `DISCORD_GUILD_ID` |
| AI agent | `DEVIN_API_KEY` |
| eBay (optional at first) | `EBAY_ENV`, `EBAY_CLIENT_ID`, `EBAY_CLIENT_SECRET`, `EBAY_RUNAME`, then `python3 scripts/ebay_oauth.py`. `setup.sh` walks through creating the keys, a sandbox test seller and the RuName. Sandbox availability varies by account. |

Database password and internal tokens are generated for you. Start with `EBAY_ENV=sandbox`.

### Domain or tunnel?

- **Domain (permanent):** point a DNS A record at your server, open ports 80 and 443, choose option 1 in `setup.sh`.
  Caddy obtains and renews the HTTPS certificate automatically.
- **No domain (trying it out):** choose option 2 (experimental: in my own test the tunnel registered but its hostname never resolved, so verify with `curl -I` before relying on it). A Cloudflare quick tunnel gives you a random `*.trycloudflare.com`
  HTTPS URL with no DNS and no open ports. The URL changes whenever the tunnel container restarts, so you would have to
  update it in the Discord and eBay portals; eBay in particular wants stable URLs for production.

## eBay compliance you must handle

- **Marketplace Account Deletion:** eBay requires production apps to expose this endpoint (or formally opt out).
  S-Mart serves it at `/ebay/marketplace-deletion` and, on every notification, removes the matching buyer identifier
  from stored sales. Check the privacy policy template against what you actually store.
- **Privacy policy / terms:** the generated pages are templates, not legal advice.

## Modularity

Everything talks to the inventory API, so pieces can live on different machines: run only the API + database on a
shared host, the Discord and sync workers on a VPS, or all of it in one compose file. Marketplace and web-store logic
lives in `sync/ebay/` (eBay) and `sync/ebay/hostinger_sync.py` + `api/integrations/hostinger/` (Hostinger store).
Adding Shopify or WooCommerce means writing a sibling of the Hostinger publisher; that adapter does not exist yet.

## Status and known gaps

Honest list, so you do not discover these the hard way:

- The stack has been run end to end on a real server with a real Discord bot: HTTPS and the generated public pages, the
  inventory API, the eBay deletion endpoint, Discord slash commands, the stock board and the intake thread flow.
  Bugs found that way are fixed in this repo (database strict mode, shared intake folder, loopback-only services).
- **Not yet verified with real accounts:** AI photo reading end to end, eBay sign-in and sync, and the Hostinger web-store
  publisher in this packaged form.
- Only eBay and the Hostinger web store have adapters. Shopify/WooCommerce are planned, not built.
- Some unit tests from the original tree were quarantined in `sync/tests/_quarantine/` (they fail against the extracted
  code and need porting). The remaining tests pass (`cd sync && python3 -m unittest discover -s tests`).
- `discord/docs/`, `discord/mail-intake/*.md` and `sync/EBAY_*.txt` are legacy notes from the original deployment
  and reference its layout.
- The Hostinger-mail intake path (email in, drafts out) is carried over but is not wired into compose.
- No hosted setup-page service is planned; the generated pages replace it.

## License

MIT, see [LICENSE](LICENSE).

## Categories (web-store collections)

Products are filed into web-store collections by their eBay category ID using the `category_map` table. The first time,
add each category yourself (afterwards the agent can map new eBay categories to the ones you already have):

```bash
curl -X PUT -H "Authorization: Bearer $SMART_API_TOKEN" -d '{"smart_category":"Components","hostinger_collection_id":"pcol_..."}' \
  https://YOUR_DOMAIN/v1/category-map/170083
```
