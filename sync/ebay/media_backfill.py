"""Copy eBay-hosted listing photos into our own storage (inventory_media).

Covers listings created directly on eBay: units_sync imports their eBay image URLs into
source_payload.image_urls; this step downloads each one and uploads it through the units
media route, so every unit's photos live on api.example.com. Idempotent: units that
already have media rows are skipped. Dry-run unless --apply.
"""
from __future__ import annotations

import argparse
import json
import os
import re
import sys
import urllib.request
import uuid
from typing import Any, Dict, List, Tuple

from . import ops_alerts
from .units_sync import UnitsApi

MAX_PER_UNIT = 12
_EPS_ID = re.compile(r"/z/([A-Za-z0-9~_-]{8,})/")


def _json_obj(v: Any) -> Dict[str, Any]:
    if isinstance(v, dict):
        return v
    try:
        d = json.loads(v) if isinstance(v, str) and v else {}
    except ValueError:
        d = {}
    return d if isinstance(d, dict) else {}


def candidate_urls(url: str) -> List[str]:
    m = _EPS_ID.search(url)
    big = f"https://i.ebayimg.com/images/g/{m.group(1)}/s-l1600.jpg" if m else ""
    return [u for u in (big, url) if u]


def _get(url: str) -> Tuple[bytes, str]:
    req = urllib.request.Request(url, headers={"User-Agent": "SMartSync/1.0"})
    with urllib.request.urlopen(req, timeout=30) as r:
        return r.read(15_000_000), r.headers.get("Content-Type", "image/jpeg").split(";")[0]


def _upload(base: str, token: str, unit_id: str, name: str, ctype: str, data: bytes) -> int:
    boundary = uuid.uuid4().hex
    body = (f"--{boundary}\r\nContent-Disposition: form-data; name=\"file\"; filename=\"{name}\"\r\n"
            f"Content-Type: {ctype}\r\n\r\n").encode() + data + f"\r\n--{boundary}--\r\n".encode()
    req = urllib.request.Request(f"{base}/units/{unit_id}/media", data=body, method="POST", headers={
        "Authorization": f"Bearer {token}", "Content-Type": f"multipart/form-data; boundary={boundary}",
        "User-Agent": "SMartSync/1.0"})
    with urllib.request.urlopen(req, timeout=60) as r:
        return r.status


def run(units: UnitsApi, *, base: str, token: str, apply: bool, limit_units: int = 10) -> Dict[str, Any]:
    rep: Dict[str, Any] = {"apply": apply, "units": 0, "uploaded": 0, "errors": [], "actions": []}
    for row in units.iter_units():
        if rep["units"] >= limit_units:
            break
        uid = str(row.get("id") or "")
        if not uid.isdecimal() or row.get("media"):
            continue
        urls = [u for u in (_json_obj(row.get("source_payload")).get("image_urls") or [])
                if isinstance(u, str) and u.startswith("https://")][:MAX_PER_UNIT]
        if not urls:
            continue
        rep["units"] += 1
        rep["actions"].append({"unit_id": uid, "photos": len(urls)})
        if not apply:
            continue
        for i, url in enumerate(urls, 1):
            for cand in candidate_urls(url):
                try:
                    data, ctype = _get(cand)
                    if not ctype.startswith("image/") or len(data) < 1000:
                        continue
                    _upload(base, token, uid, f"ebay_{row.get('ebay_item_id') or uid}_{i}.jpg", ctype, data)
                    rep["uploaded"] += 1
                    break
                except Exception as e:  # noqa: BLE001
                    last = f"{type(e).__name__}: {str(e)[:100]}"
            else:
                rep["errors"].append({"unit_id": uid, "photo": i, "error": last if 'last' in dir() else "no image"})
    return rep


def main(argv: List[str] | None = None) -> int:
    p = argparse.ArgumentParser()
    p.add_argument("--apply", action="store_true")
    p.add_argument("--limit-units", type=int, default=10)
    p.add_argument("--report", default="")
    a = p.parse_args(argv)
    token = os.environ.get("SMART_API_TOKEN") or os.environ.get("SMART_MCP_TOKEN") or ""
    base = (os.environ.get("SMART_API_BASE") or "https://api.example.com/v1").rstrip("/")
    if not token:
        print("SMART_API_TOKEN required", file=sys.stderr)
        return 2
    rep = run(UnitsApi(base, token), base=base, token=token, apply=a.apply, limit_units=a.limit_units)
    if a.report:
        with open(a.report, "w") as f:
            json.dump(rep, f)
    for e in rep["errors"][:3]:
        ops_alerts.alert("media-backfill", f"unit {e['unit_id']} photo {e['photo']}: {e['error']}",
                         key=f"media-backfill:{e['unit_id']}:{e['photo']}")
    print(json.dumps(rep, sort_keys=True))
    return 1 if rep["errors"] else 0


if __name__ == "__main__":
    raise SystemExit(main())
