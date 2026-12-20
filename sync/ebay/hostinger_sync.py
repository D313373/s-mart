"""Hostinger reconciliation and bounded catalog coordination.

Live order ingestion fails closed. The PHP catalog adapter owns remote product
writes; the shared sale transaction must be deployed before enabling orders.
Never infer product identity from SKU/title.
"""

from __future__ import annotations

import argparse
import copy
import datetime as _dt
import hashlib
import json
import os
import sys
import time
import urllib.error
import urllib.parse
import urllib.request
import uuid
from decimal import Decimal, InvalidOperation
from pathlib import Path
from typing import Any, Callable, Dict, Iterable, List, Mapping, Optional, Tuple

from . import ops_alerts, units_sync
from .sold_sync import _ident, _json_obj, is_off_shelf_status

Transport = Callable[[str, str, Optional[Mapping[str, str]], Optional[bytes]], Tuple[int, Any]]

HOSTINGER_API_BASE = "https://developers.hostinger.com/api/ecommerce/v1"
DEFAULT_STORE_ID = "store_01KTSYG2NREKZTQQDFY5HBKFA7"
DEFAULT_STATE = "/opt/smart-discord-ops/state/hostinger-sync.json"


def _http_transport(method: str, url: str, headers: Optional[Mapping[str, str]], body: Optional[bytes]) -> Tuple[int, Any]:
    req = urllib.request.Request(url, data=body, headers=dict(headers or {}), method=method)
    try:
        with urllib.request.urlopen(req, timeout=60) as resp:
            raw = resp.read().decode("utf-8", errors="replace")
            return resp.status, (json.loads(raw) if raw.strip() else {})
    except urllib.error.HTTPError as err:
        raw = err.read().decode("utf-8", errors="replace")
        retry_after = err.headers.get("Retry-After") if err.headers else None
        try:
            data = json.loads(raw) if raw.strip() else {}
        except json.JSONDecodeError:
            data = {"raw": raw[:500]}
        if err.code == 429:
            data = {"retry_after": retry_after, "error": "rate_limited"}
        return err.code, data


def _query(params: Mapping[str, Any]) -> str:
    pairs: List[Tuple[str, str]] = []
    for key, value in params.items():
        if value in (None, ""):
            continue
        is_array = isinstance(value, (list, tuple))
        values = value if is_array else [value]
        for item in values:
            pairs.append((f"{key}[]" if is_array and not key.endswith("[]") else key, str(item)))
    return urllib.parse.urlencode(pairs)


class HostingerApi:
    """Small JSON client for the public Hostinger ecommerce API."""

    def __init__(self, token: str, store_id: str, *, base: str = HOSTINGER_API_BASE, transport: Transport = _http_transport,
                 pace: float = 0.1, sleep: Callable[[float], None] = time.sleep):
        self.token = token
        self.store_id = store_id
        self.base = base.rstrip("/")
        self._t = transport
        self.pace = max(0.0, pace)
        self.sleep = sleep

    def _headers(self, body: bool = False) -> Dict[str, str]:
        out = {
            "Authorization": f"Bearer {self.token}",
            "Accept": "application/json",
            "User-Agent": "SMartSync/1.0 (+https://example.com)",
        }
        if body:
            out["Content-Type"] = "application/json"
        return out

    def request(self, method: str, path: str, body: Optional[Mapping[str, Any]] = None) -> Tuple[int, Any]:
        if method != "GET" or body is not None:
            raise RuntimeError("Python Hostinger adapter is read-only; use the PHP catalog adapter")
        if self.pace:
            self.sleep(self.pace)
        status, data = self._t(method, f"{self.base}{path}", self._headers(), None)
        if status == 429:
            retry = data.get("retry_after") if isinstance(data, Mapping) else None
            try:
                delay = max(0.0, float(retry))
            except (ValueError, TypeError):
                delay = 60.0
            if method == "GET":
                if delay > 120:
                    raise RuntimeError("Hostinger rate limited; defer until Retry-After")
                self.sleep(delay)
                status, data = self._t(method, f"{self.base}{path}", self._headers(False), None)
        if not (200 <= status < 300):
            raise RuntimeError(f"Hostinger {method} {path} HTTP {status}: {str(data)[:220]}")
        return status, data

    def _paged(self, path: str, params: Optional[Mapping[str, Any]] = None) -> List[Dict[str, Any]]:
        out: List[Dict[str, Any]] = []
        page = 1
        while True:
            q = dict(params or {})
            q["page"] = page
            sep = "&" if "?" in path else "?"
            _, data = self.request("GET", f"{path}{sep}{_query(q)}")
            rows = data.get("data") if isinstance(data, Mapping) else []
            if not isinstance(rows, list):
                return out
            out.extend(x for x in rows if isinstance(x, dict))
            meta = data.get("meta") if isinstance(data, Mapping) and isinstance(data.get("meta"), Mapping) else {}
            total = meta.get("total")
            per_page = meta.get("per_page") or len(rows)
            try:
                if total is not None and page * int(per_page) >= int(total):
                    return out
            except (TypeError, ValueError):
                pass
            if not rows:
                return out
            page += 1
            if page > 100:
                raise RuntimeError("Hostinger pagination exceeded 100 pages")

    def list_products(self) -> List[Dict[str, Any]]:
        return self._paged(f"/stores/{self.store_id}/products", {"include": ["variants", "media"]})

    def list_captured_orders(self, *, created_at_from: str = "") -> List[Dict[str, Any]]:
        params: Dict[str, Any] = {"payment_status": ["captured"]}
        if created_at_from:
            params["created_at_from"] = created_at_from
        return self._paged(f"/stores/{self.store_id}/orders", params)

    def get_order(self, order_id: str) -> Dict[str, Any]:
        _, data = self.request("GET", f"/stores/{self.store_id}/orders/{urllib.parse.quote(order_id, safe='')}")
        obj = data.get("data") if isinstance(data, Mapping) else None
        return dict(obj) if isinstance(obj, Mapping) else {}

def load_state(path: Path) -> Dict[str, Dict[str, Any]]:
    try:
        data = json.loads(path.read_text(encoding="utf-8"))
    except (OSError, ValueError):
        data = {}
    return {
        "seen": dict(data.get("seen") or {}),
        "applied": dict(data.get("applied") or {}),
        "image_uploaded": dict(data.get("image_uploaded") or {}),
        "image_failed": dict(data.get("image_failed") or {}),
    }


def save_state(path: Path, state: Mapping[str, Any]) -> None:
    path.parent.mkdir(parents=True, exist_ok=True)
    tmp = path.with_suffix(".tmp")
    tmp.write_text(json.dumps(state, sort_keys=True), encoding="utf-8")
    tmp.replace(path)


def _price_minor(row: Mapping[str, Any]) -> Optional[int]:
    try:
        if row.get("price_minor") not in (None, ""):
            return max(1, int(float(str(row.get("price_minor")))))
        if row.get("list_price") not in (None, ""):
            return max(1, int((Decimal(str(row.get("list_price"))) * 100).quantize(Decimal("1"))))
    except (TypeError, ValueError, InvalidOperation):
        return None
    return None


def _variant_price(variant: Mapping[str, Any]) -> Optional[int]:
    prices = variant.get("prices")
    if isinstance(prices, list) and prices and isinstance(prices[0], Mapping):
        try:
            return int(float(str(prices[0].get("amount"))))
        except (TypeError, ValueError):
            return None
    return None


def _variant_qty(variant: Mapping[str, Any]) -> Optional[int]:
    try:
        if variant.get("inventory_quantity") in (None, ""):
            return None
        return max(0, int(float(str(variant.get("inventory_quantity")))))
    except (TypeError, ValueError):
        return None


def _product_media_urls(product: Mapping[str, Any]) -> List[str]:
    out: List[str] = []
    media = product.get("media")
    if isinstance(media, list):
        for item in media:
            if isinstance(item, Mapping) and _ident(item.get("url")):
                out.append(_ident(item.get("url")))
    return out


def _unit_image_urls(row: Mapping[str, Any]) -> List[str]:
    out: List[str] = []
    media = row.get("media")
    if isinstance(media, list):
        for item in media:
            if isinstance(item, Mapping) and _ident(item.get("url")):
                out.append(_ident(item.get("url")))
    payload = _json_obj(row.get("source_payload"))
    urls = payload.get("image_urls")
    if isinstance(urls, list):
        for url in urls:
            if isinstance(url, str) and url.startswith("https://") and url not in out:
                out.append(url)
    return out


def _hostinger_mapping(row: Mapping[str, Any]) -> Dict[str, Any]:
    payload = _json_obj(row.get("source_payload"))
    mapping = payload.get("hostinger")
    return dict(mapping) if isinstance(mapping, Mapping) else {}


def match_variant_row(rows: Iterable[Mapping[str, Any]], product: Mapping[str, Any], variant: Mapping[str, Any], *, sellable_only: bool = False, store_id: str = "") -> Optional[Dict[str, Any]]:
    candidates = []
    for row in rows:
        if sellable_only and is_off_shelf_status(row.get("status")):
            continue
        candidates.append(row)
    product_id = _ident(product.get("id"))
    variant_id = _ident(variant.get("id"))
    verified = []
    for row in candidates:
        mapping = _hostinger_mapping(row)
        if variant_id and _ident(mapping.get("variant_id")) == variant_id:
            if product_id and _ident(mapping.get("product_id")) == product_id and store_id and _ident(mapping.get("store_id")) == store_id:
                verified.append(row)
        elif product_id and variant_id and _ident(mapping.get("product_id")) == product_id and not _ident(mapping.get("variant_id")):
            # Legacy product-only mapping is ambiguous for a multivariant product.
            continue
    if len(verified) == 1:
        return dict(verified[0])
    return None


def variant_entries(products: Iterable[Mapping[str, Any]]) -> List[Dict[str, Any]]:
    out: List[Dict[str, Any]] = []
    for product in products:
        variants = product.get("variants")
        if not isinstance(variants, list):
            continue
        for variant in variants:
            if isinstance(variant, Mapping):
                out.append({"product": dict(product), "variant": dict(variant)})
    return out


def sale_key(order: Mapping[str, Any], item: Mapping[str, Any]) -> str:
    return f"{_ident(order.get('id'))}:{_ident(item.get('id'))}"


def sale_payload(order: Mapping[str, Any], item: Mapping[str, Any], row: Mapping[str, Any]) -> Dict[str, Any]:
    """Minimal internal sale provenance; intentionally no customer/address/phone/email fields."""
    qty = max(1, int(float(_ident(item.get("quantity")) or 1)))
    return {
        "kind": "hostinger_order_sale",
        "order_id": _ident(order.get("id")),
        "order_display_id": str(order.get("display_id") or ""),
        "line_item_id": _ident(item.get("id")),
        "variant_id": _ident(item.get("variant_id")),
        "sku": _ident(item.get("sku")),
        "quantity": qty,
        "unit_price_minor": int(float(_ident(item.get("unit_price")) or 0)),
        "total_minor": int(float(_ident(item.get("total")) or 0)),
        "currency": _ident(order.get("currency_code")) or _ident(row.get("currency")) or "usd",
        "order_created_at": _ident(order.get("created_at")),
        "order_payment_status": _ident(order.get("payment_status")),
        "order_fulfillment_status": _ident(order.get("fulfillment_status")),
        "parent_unit_id": _ident(row.get("id")) or _ident(row.get("unit_id")),
    }


def _hostinger_sales(row: Mapping[str, Any]) -> Dict[str, Any]:
    payload = _json_obj(row.get("source_payload"))
    sales = payload.get("hostinger_sales")
    return dict(sales) if isinstance(sales, Mapping) else {}


def _merged_sales_payload(row: Mapping[str, Any], key: str, sale: Mapping[str, Any]) -> Dict[str, Any]:
    payload = _json_obj(row.get("source_payload"))
    sales = payload.get("hostinger_sales") if isinstance(payload.get("hostinger_sales"), Mapping) else {}
    merged_sales = dict(sales)
    merged_sales[key] = dict(sale)
    payload["hostinger_sales"] = merged_sales
    return payload


def _sold_status(order: Mapping[str, Any]) -> str:
    fulfillment = _ident(order.get("fulfillment_status"))
    return f"sold:{fulfillment}" if fulfillment else "sold"


def _row_with_sale(rows: Iterable[Mapping[str, Any]], key: str) -> Optional[Dict[str, Any]]:
    for row in rows:
        if key in _hostinger_sales(row):
            return dict(row)
    return None


def run_order_sync(
    orders: Iterable[Mapping[str, Any]],
    rows: List[Dict[str, Any]],
    units: Any,
    *,
    state_path: Path,
    apply: bool = False,
    notify: bool = True,
    environ: Optional[Mapping[str, str]] = None,
    post: Optional[Callable[..., Any]] = None,
    clock: Callable[[], str] = lambda: time.strftime("%Y-%m-%dT%H:%M:%SZ", time.gmtime()),
) -> Dict[str, Any]:
    if apply:
        raise RuntimeError("Hostinger live order ingestion is disabled pending shared sale API deployment and approval")
    env = environ if environ is not None else os.environ
    post = post or ops_alerts.channel_post
    state = load_state(state_path)
    report: Dict[str, Any] = {"orders": 0, "new_lines": 0, "applied": 0, "would_apply": 0, "unmatched": 0, "status_updates": 0, "errors": [], "lines": []}
    products_rows = [dict(r) for r in rows]

    for summary in orders:
        report["orders"] += 1
        order = dict(summary)
        if not order.get("items"):
            # Tests and callers can pass detail objects directly; the CLI resolves summaries first.
            continue
        for item in order.get("items") or []:
            if not isinstance(item, Mapping):
                continue
            key = sale_key(order, item)
            qty = max(1, int(float(_ident(item.get("quantity")) or 1)))
            entry: Dict[str, Any] = {"order": _ident(order.get("id")), "line": _ident(item.get("id")), "qty": qty, "title": _ident(item.get("title"))[:70]}
            existing = _row_with_sale(products_rows, key)
            if existing is not None:
                sale = sale_payload(order, item, existing)
                old = _hostinger_sales(existing).get(key) if isinstance(_hostinger_sales(existing).get(key), Mapping) else {}
                changed = any((old.get(f) or "") != (sale.get(f) or "") for f in ("order_fulfillment_status", "order_payment_status"))
                desired_status = _sold_status(order)
                status_mismatch = is_off_shelf_status(existing.get("status")) and _ident(existing.get("status")) != desired_status
                if changed or status_mismatch:
                    body: Dict[str, Any] = {"source_payload": _merged_sales_payload(existing, key, sale)}
                    if status_mismatch:
                        body["status"] = desired_status
                    if apply:
                        try:
                            st, data = units.patch_unit(_ident(existing.get("id")) or _ident(existing.get("unit_id")), body)
                        except Exception as e:  # noqa: BLE001
                            st, data = 0, str(e)
                        if 200 <= st < 300:
                            report["status_updates"] += 1
                            existing["source_payload"] = body["source_payload"]
                            if "status" in body:
                                existing["status"] = body["status"]
                        else:
                            report["errors"].append(f"{key}: status PATCH HTTP {st} {str(data)[:100]}")
                    entry["status_update"] = True
                if apply:
                    state["applied"].setdefault(key, clock())
                report["lines"].append(entry)
                continue

            row = match_variant_row(products_rows, {}, {"id": _ident(item.get("variant_id"))}, sellable_only=True)
            entry["unit"] = _ident((row or {}).get("id")) or None
            if key not in state["seen"]:
                report["new_lines"] += 1
                if row is None:
                    report["unmatched"] += 1
                    msg = f"Hostinger order {_ident(order.get('display_id')) or _ident(order.get('id'))}: {entry['title'] or 'item'} x{qty} matches NO unit (sku {_ident(item.get('sku')) or '-'}). Needs a human."
                else:
                    on_hand = int(float(_ident(row.get("qty_on_hand")) or 0))
                    msg = f"Hostinger order {_ident(order.get('display_id')) or _ident(order.get('id'))}: {entry['title'] or 'item'} x{qty} -> unit {_ident(row.get('id'))} (qty {on_hand} -> {max(0, on_hand - qty)}) {'will apply' if apply else 'dry run, not applied'}"
                if notify and apply:
                    post("orders-cs", msg, environ=env)
                if apply:
                    state["seen"][key] = clock()
                entry["notice"] = msg
            if row is None or key in state["applied"]:
                report["lines"].append(entry)
                continue
            on_hand = int(float(_ident(row.get("qty_on_hand")) or 0))
            new_qty = max(0, on_hand - qty)
            sale = sale_payload(order, item, row)
            body = {"qty_on_hand": new_qty, "source_payload": _merged_sales_payload(row, key, sale)}
            if new_qty == 0 and not is_off_shelf_status(row.get("status")):
                body["status"] = _sold_status(order)
            if not apply:
                report["would_apply"] += 1
                entry["would_apply"] = {"qty_on_hand": new_qty, **({"status": body["status"]} if "status" in body else {})}
                report["lines"].append(entry)
                continue
            try:
                st, data = units.patch_unit(_ident(row.get("id")) or _ident(row.get("unit_id")), body)
            except Exception as e:  # noqa: BLE001
                st, data = 0, str(e)
            if 200 <= st < 300:
                state["applied"][key] = clock()
                report["applied"] += 1
                entry["applied"] = {"qty_on_hand": new_qty, **({"status": body["status"]} if "status" in body else {})}
                row["qty_on_hand"] = new_qty
                row["source_payload"] = body["source_payload"]
                if "status" in body:
                    row["status"] = body["status"]
                for idx, original in enumerate(products_rows):
                    if _ident(original.get("id")) == _ident(row.get("id")):
                        products_rows[idx] = dict(row)
                        break
            else:
                report["errors"].append(f"{key}: PATCH HTTP {st} {str(data)[:100]}")
                ops_alerts.alert("hostinger-sync", f"could not apply Hostinger order {_ident(order.get('id'))} to unit {_ident(row.get('id'))}: HTTP {st}", key="hostinger-sync:order-patch")
            report["lines"].append(entry)

    if apply:
        save_state(state_path, state)
    return report


def product_sync_action(row: Mapping[str, Any], product: Mapping[str, Any], variant: Mapping[str, Any]) -> Dict[str, Any]:
    db_qty = int(float(_ident(row.get("qty_on_hand")) or 0))
    host_qty = _variant_qty(variant)
    manage = bool(variant.get("manage_inventory"))
    patch: Dict[str, Any] = {"variant_id": _ident(variant.get("id"))}
    reasons: List[str] = []
    price = _price_minor(row)
    host_price = _variant_price(variant)
    if price is not None and price != host_price:
        patch["prices"] = [{"amount": price, "currency": (_ident(row.get("currency")) or "usd").lower()[:3]}]
        reasons.append("price")
    if not manage:
        patch["manage_inventory"] = True
        patch["inventory_quantity"] = db_qty
        reasons.append("initialize_inventory")
    elif host_qty is not None and db_qty < host_qty:
        patch["inventory_quantity"] = db_qty
        reasons.append("decrease_inventory")
    elif host_qty is not None and db_qty > host_qty:
        reasons.append("hostinger_lower_than_db_possible_unimported_sale")
    return {"patch": patch, "reasons": reasons, "db_qty": db_qty, "host_qty": host_qty, "price": price, "host_price": host_price}


def run_product_sync(
    rows: List[Dict[str, Any]],
    products: List[Dict[str, Any]],
    hostinger: Any,
    units: Any,
    *,
    state_path: Path,
    apply: bool = False,
    create_missing: bool = False,
    upload_images: bool = True,
    pause: float = 0.0,
    sleep: Callable[[float], None] = time.sleep,
    clock: Callable[[], str] = lambda: time.strftime("%Y-%m-%dT%H:%M:%SZ", time.gmtime()),
) -> Dict[str, Any]:
    if apply:
        raise RuntimeError("Hostinger product writes are owned by the PHP catalog adapter; Python is read-only")
    state = load_state(state_path)
    entries = variant_entries(products)
    matched_units: set[str] = set()
    report: Dict[str, Any] = {"products": len(products), "variants": len(entries), "matched": 0, "unmatched_variants": 0, "mapping_would_update": 0, "mapping_updated": 0, "variant_would_update": 0, "variant_updated": 0, "image_would_upload": 0, "image_uploaded": 0, "created": 0, "errors": [], "actions": []}

    for entry in entries:
        product, variant = entry["product"], entry["variant"]
        row = match_variant_row(rows, product, variant, store_id=getattr(hostinger, "store_id", ""))
        action: Dict[str, Any] = {"product_id": _ident(product.get("id")), "variant_id": _ident(variant.get("id")), "sku": _ident(variant.get("sku")), "title": _ident(product.get("title"))[:70]}
        if row is None:
            report["unmatched_variants"] += 1
            action["unmatched"] = True
            report["actions"].append(action)
            continue
        report["matched"] += 1
        unit_key = _ident(row.get("id")) or _ident(row.get("unit_id"))
        matched_units.add(unit_key)
        action["unit"] = unit_key
        mapping = {
            "store_id": getattr(hostinger, "store_id", ""),
            "product_id": _ident(product.get("id")),
            "variant_id": _ident(variant.get("id")),
            "hostinger_sku": _ident(variant.get("sku")),
        }
        existing_mapping = _hostinger_mapping(row)
        mapping_needed = any(_ident(existing_mapping.get(k)) != _ident(v) for k, v in mapping.items() if v)
        if mapping_needed:
            report["mapping_would_update"] += 1
            action["mapping"] = mapping

        sync = product_sync_action(row, product, variant)
        action.update({k: sync[k] for k in ("reasons", "db_qty", "host_qty", "price", "host_price")})
        patch = dict(sync["patch"])
        write_needed = len(patch) > 1 and sync["reasons"] and "hostinger_lower_than_db_possible_unimported_sale" not in sync["reasons"]
        # Price-only patches are valid; possible-sale mismatch alone never writes.
        if len(patch) > 1 and ("price" in sync["reasons"] or "initialize_inventory" in sync["reasons"] or "decrease_inventory" in sync["reasons"]):
            write_needed = True
        if write_needed:
            report["variant_would_update"] += 1
            action["variant_patch"] = patch

        if upload_images:
            remote_urls = set(_product_media_urls(product))
            urls = _unit_image_urls(row)[:4]
            for index, url in enumerate(urls):
                if url in remote_urls:
                    continue
                digest = hashlib.sha256(url.encode("utf-8")).hexdigest()[:16]
                image_key = f"{_ident(product.get('id'))}:{digest}"
                if image_key in state["image_uploaded"]:
                    continue
                failed_at = _ident(state["image_failed"].get(image_key))
                if failed_at:
                    # Retry failures at most once per day.
                    try:
                        failed_dt = _dt.datetime.fromisoformat(failed_at.replace("Z", "+00:00"))
                        if (_dt.datetime.now(_dt.timezone.utc) - failed_dt).total_seconds() < 86400:
                            continue
                    except ValueError:
                        pass
                report["image_would_upload"] += 1
                action.setdefault("images", []).append(url)
        report["actions"].append(action)

    if create_missing:
        for row in rows:
            unit_key = _ident(row.get("id")) or _ident(row.get("unit_id"))
            if unit_key in matched_units or is_off_shelf_status(row.get("status")) or int(float(_ident(row.get("qty_on_hand")) or 0)) <= 0:
                continue
            price = _price_minor(row)
            if price is None:
                continue
            action = {"unit": unit_key, "title": _ident(row.get("title"))[:70],
                      "identity_review_required": True,
                      "creation_authorized": False}
            report["actions"].append(action)

    return report


def _resolve_order_details(api: HostingerApi, summaries: Iterable[Mapping[str, Any]]) -> List[Dict[str, Any]]:
    out: List[Dict[str, Any]] = []
    for summary in summaries:
        oid = _ident(summary.get("id"))
        if not oid:
            continue
        detail = api.get_order(oid)
        if detail:
            out.append(detail)
    return out


def sync_one_linked_unit(units: units_sync.UnitsApi, hostinger: HostingerApi, unit_id: str,
                         *, apply: bool, image_limit: int = 0,
                         ebay_state: Optional[Callable[[Mapping[str, Any]], Mapping[str, Any]]] = None) -> Dict[str, Any]:
    """The scheduler coordinates one mapped unit; PHP remains the sole Hostinger writer."""
    report: Dict[str, Any] = {"unit_id": unit_id, "apply": apply, "updated": 0, "would_update": 0, "errors": []}
    row = units.get_unit(unit_id)
    if not row or _ident(row.get("id")) != unit_id:
        report["errors"].append("unit_not_found")
        return report
    code, plan_response = units._rt("POST", f"/sync/hostinger/units/{unit_id}",
                                    {"action": "update", "dry_run": True, "image_limit": image_limit})
    if code != 200 or not isinstance(plan_response, Mapping) or not isinstance(plan_response.get("plan"), Mapping):
        report["errors"].append(f"mapped_unit_preview_http_{code}")
        return report
    plan = plan_response["plan"]
    product_id = _ident(plan.get("product_id"))
    if not product_id.startswith("prod_") or _ident(plan.get("store_id")) != hostinger.store_id:
        report["errors"].append("unverified_store_or_product")
        return report
    _, data = hostinger.request("GET", f"/stores/{hostinger.store_id}/products?"
                               f"product_ids={urllib.parse.quote(product_id, safe='')}&include%5B%5D=variants")
    products = data.get("data") if isinstance(data, Mapping) else None
    if not isinstance(products, list) or len(products) != 1 or _ident(products[0].get("id")) != product_id:
        report["errors"].append("remote_product_identity_conflict")
        return report
    product = products[0]
    variants = product.get("variants")
    if not isinstance(variants, list) or len(variants) != 1:
        report["errors"].append("remote_variant_identity_conflict")
        return report
    variant = variants[0]
    desired = plan.get("variant")
    if not isinstance(variant, Mapping) or not isinstance(desired, Mapping):
        report["errors"].append("remote_variant_shape_conflict")
        return report
    db_qty = int(desired["inventory_quantity"])
    remote_qty = _int_or_none(variant.get("inventory_quantity"))
    prices = variant.get("prices") or []
    if remote_qty is None or not isinstance(prices, list) or len(prices) != 1:
        report["errors"].append("remote_inventory_shape_conflict")
        return report
    target_price = (desired.get("prices") or [{}])[0].get("amount")
    changed = (remote_qty != db_qty or not variant.get("manage_inventory") or
               bool(plan.get("images")) or
               bool(plan.get("collection_pending")) or
               _ident(variant.get("sku")) != _ident(desired.get("sku")) or
               _int_or_none(prices[0].get("amount")) != _int_or_none(target_price) or
               _ident(product.get("title")) != _ident(plan.get("product", {}).get("name")) or
               _ident(product.get("status")) != _ident(plan.get("product", {}).get("status")))
    report.update(db_qty=db_qty, hostinger_qty=remote_qty, tracked=bool(variant.get("manage_inventory")))
    if not changed:
        report["skipped"] = "already_synced"
        return report
    if remote_qty < db_qty and variant.get("manage_inventory"):
        # Without Hostinger order ingestion, an apparent increase might restore
        # inventory sold on Hostinger. Only the zero-order test store may increase.
        _, orders = hostinger.request("GET", f"/stores/{hostinger.store_id}/orders?page=1")
        meta = orders.get("meta") if isinstance(orders, Mapping) else None
        lines = orders.get("data") if isinstance(orders, Mapping) else None
        if not isinstance(meta, Mapping) or meta.get("total") != 0 or lines != []:
            report["errors"].append("remote_sale_review_required")
            return report
        if _ident(row.get("ebay_sku")) or _ident(row.get("ebay_offer_id")):
            if ebay_state is None:
                from .auth import get_user_access_token
                from .quantity_sync import EbayQuantityClient
                ebay_state = EbayQuantityClient(get_user_access_token).fetch_state
            current_ebay = ebay_state(row)
            ebay_qty = _int_or_none(current_ebay.get("ebay_qty"))
            if ebay_qty is None or ebay_qty < db_qty or not current_ebay.get("active"):
                report["errors"].append("ebay_stock_discrepancy")
                return report
    report["would_update"] = 1
    if not apply:
        return report
    fresh_code, fresh = units._rt("GET", f"/units/{unit_id}")
    if fresh_code != 200:
        report["errors"].append("inventory_refresh_failed")
        return report
    if not fresh or (fresh.get("qty_on_hand"), fresh.get("status"), fresh.get("price_minor")) != (
            row.get("qty_on_hand"), row.get("status"), row.get("price_minor")):
        report["errors"].append("inventory_changed_during_preview")
        return report
    key = f"hostinger-{unit_id}-{uuid.uuid4().hex}"
    code, result = units._rt("POST", f"/sync/hostinger/units/{unit_id}",
                             {"action": "update", "dry_run": False,
                              "image_limit": image_limit, "idempotency_key": key})
    if code != 200 or not isinstance(result, Mapping) or not result.get("ok"):
        report["errors"].append(f"php_writer_http_{code}_reconcile_before_retry")
        return report
    report["updated"] = 1
    return report


def run_catalog_batch(units: units_sync.UnitsApi, hostinger: HostingerApi, *, apply: bool,
                      batch_size: int = 5, image_limit: int = 4) -> Dict[str, Any]:
    """Plan approved units; PHP alone creates products and persists remote IDs."""
    if not 1 <= batch_size <= 10:
        raise ValueError("batch_size must be 1..10")
    report: Dict[str, Any] = {"apply": apply, "eligible": 0, "planned": 0,
                              "updated": 0, "created": 0, "review": 0, "errors": [], "actions": [], "unmapped_categories": []}
    rows = list(units.iter_units())
    report["eligible"] = sum(_ident(r.get("status")) in ("active", "live") for r in rows)
    for row in rows:
        if report["planned"] >= batch_size:
            break
        unit_id = _ident(row.get("id"))
        if not unit_id.isdecimal():
            continue
        sellable = _ident(row.get("status")) in ("active", "live")
        try:
            code, response = units._rt("POST", f"/sync/hostinger/units/{unit_id}",
                                       {"action": "update", "dry_run": True, "image_limit": image_limit})
            if code == 200:
                dry_plan = response.get("plan") if isinstance(response, Mapping) else None
                if sellable and isinstance(dry_plan, Mapping) and not dry_plan.get("collection_id"):
                    report["unmapped_categories"].append({"unit_id": unit_id, "category_id": _ident(dry_plan.get("category_id"))})
                result = sync_one_linked_unit(units, hostinger, unit_id, apply=False, image_limit=image_limit)
                if result.get("errors"):
                    report["errors"].append({"unit_id": unit_id, "error": result["errors"][0]})
                    continue
                if not result["would_update"]:
                    continue
                action = "update"
                preview = None
            elif code == 409 and isinstance(response, Mapping) and response.get("error") == "hostinger_mapping_required":
                if not sellable:
                    continue
                code, preview = units._rt("POST", f"/sync/hostinger/units/{unit_id}",
                                          {"action": "create", "dry_run": True, "image_limit": image_limit})
                if code != 200 or not isinstance(preview, Mapping):
                    report["errors"].append({"unit_id": unit_id, "error": f"create_preview_http_{code}"})
                    continue
                action = "create"
            else:
                report["errors"].append({"unit_id": unit_id, "error": f"mapping_preview_http_{code}"})
                continue
            report["planned"] += 1
            report["actions"].append({"unit_id": unit_id, "action": action})
            if not apply:
                continue
            if action == "update":
                result = sync_one_linked_unit(units, hostinger, unit_id, apply=True, image_limit=image_limit)
                if result.get("errors") == ["php_writer_http_409_reconcile_before_retry"]:
                    recovered, reason = _recover_known_create(units, unit_id)
                    if recovered:
                        result = sync_one_linked_unit(units, hostinger, unit_id, apply=True, image_limit=image_limit)
                    else:
                        result["errors"] = [reason]
                if result.get("errors"):
                    report["errors"].append({"unit_id": unit_id, "error": result["errors"][0]})
                else:
                    report["updated"] += result["updated"]
            else:
                fresh_code, fresh = units._rt("GET", f"/units/{unit_id}")
                if fresh_code != 200 or fresh.get("qty_on_hand") != row.get("qty_on_hand") or fresh.get("status") != row.get("status"):
                    report["errors"].append({"unit_id": unit_id, "error": "inventory_changed_during_preview"})
                    continue
                if _ident(fresh.get("ebay_sku")) or _ident(fresh.get("ebay_offer_id")):
                    from .auth import get_user_access_token
                    from .quantity_sync import EbayQuantityClient
                    ebay_state = EbayQuantityClient(get_user_access_token).fetch_state(fresh)
                    ebay_qty = _int_or_none(ebay_state.get("ebay_qty"))
                    if ebay_qty is None or ebay_qty < int(fresh["qty_on_hand"]) or not ebay_state.get("active"):
                        report["errors"].append({"unit_id": unit_id, "error": "ebay_stock_discrepancy"})
                        continue
                key = f"hostinger-create-{unit_id}-{uuid.uuid4().hex}"
                code, outcome = units._rt("POST", f"/sync/hostinger/units/{unit_id}", {
                    "action": "create", "dry_run": False, "image_limit": image_limit,
                    "confirm_create": True, "catalog_digest": preview["review"]["catalog_digest"],
                    "idempotency_key": key,
                })
                if code != 200 or not isinstance(outcome, Mapping) or not outcome.get("ok"):
                    report["errors"].append({"unit_id": unit_id, "error": f"php_create_http_{code}_reconcile_before_retry"})
                else:
                    report["created"] += 1
        except Exception as exc:  # noqa: BLE001
            report["errors"].append({"unit_id": unit_id, "error": f"{type(exc).__name__}_reconcile_before_retry"})
    return report


def _recover_known_create(units: units_sync.UnitsApi, unit_id: str) -> Tuple[bool, str]:
    """Only resume a saved create with a known remote ID and verified untouched product."""
    path = f"/sync/hostinger/units/{unit_id}"
    code, preview = units._rt("POST", path, {"action": "recover", "dry_run": True})
    if code != 200 or not isinstance(preview, Mapping) or preview.get("ready") is not True:
        return False, "known_create_recovery_not_verified"
    key = f"hostinger-recover-{unit_id}-{uuid.uuid4().hex}"
    code, result = units._rt("POST", path, {"action": "recover", "dry_run": False,
                                             "confirm_reconcile": True, "idempotency_key": key})
    if code != 200 or not isinstance(result, Mapping) or result.get("ok") is not True:
        return False, f"known_create_recovery_http_{code}_reconcile_before_retry"
    return True, ""


def _int_or_none(value: Any) -> Optional[int]:
    try:
        return int(value) if value is not None else None
    except (TypeError, ValueError):
        return None


def build_parser() -> argparse.ArgumentParser:
    p = argparse.ArgumentParser(description="Synchronize Hostinger ecommerce orders/products with S-Mart units")
    g = p.add_mutually_exclusive_group()
    g.add_argument("--dry-run", action="store_true")
    g.add_argument("--apply", action="store_true", help="write S-Mart/Hostinger (also needs HOSTINGER_SYNC_APPLY=1)")
    p.add_argument("--store-id", default=os.environ.get("HOSTINGER_STORE_ID") or DEFAULT_STORE_ID)
    p.add_argument("--state", help=f"state file (default {DEFAULT_STATE})")
    p.add_argument("--skip-orders", action="store_true")
    p.add_argument("--skip-products", action="store_true")
    p.add_argument("--create-missing", action="store_true", help="preview unmatched units for staff identity review; never creates")
    p.add_argument("--unit-id", help="preview one numeric inventory unit (does not authorize publication)")
    p.add_argument("--catalog-batch", action="store_true", help="bounded approved-unit publish preview; apply needs a separate batch gate")
    p.add_argument("--batch-size", type=int, default=5)
    p.add_argument("--no-images", action="store_true")
    p.add_argument("--image-limit", type=int, default=4)
    p.add_argument("--pause", type=float, default=0.1)
    p.add_argument("--env-file")
    p.add_argument("--report")
    return p


def main(argv: Optional[List[str]] = None) -> int:
    args = build_parser().parse_args(argv)
    if args.env_file:
        units_sync._load_env_file(args.env_file)
    else:
        units_sync._load_env_file("/opt/smart-discord-ops/.env")
    apply = bool(args.apply) and os.environ.get("HOSTINGER_SYNC_APPLY") == "1"
    if args.apply and not apply:
        print("--apply ignored: HOSTINGER_SYNC_APPLY is not 1 (dry run)", file=sys.stderr)
    if apply and not args.catalog_batch and (not args.unit_id or args.unit_id != os.environ.get("HOSTINGER_CATALOG_UNIT_ID")):
        print("Hostinger apply requires the configured one-unit allowlist", file=sys.stderr)
        return 2
    if apply and args.catalog_batch and os.environ.get("HOSTINGER_SYNC_BATCH_APPLY") != "1":
        print("Hostinger catalog batch apply is disabled", file=sys.stderr)
        return 2
    if args.catalog_batch and args.unit_id:
        print("--catalog-batch cannot be combined with --unit-id", file=sys.stderr)
        return 2
    image_limit = 0 if args.no_images else max(0, min(4, args.image_limit))
    units_token = os.environ.get("SMART_API_TOKEN") or os.environ.get("SMART_MCP_TOKEN") or ""
    hostinger_token = os.environ.get("HOSTINGER_ECOMMERCE_API_TOKEN") or os.environ.get("HOSTINGER_API_TOKEN") or os.environ.get("HOSTINGER_DB_API_TOKEN") or ""
    if not units_token or not hostinger_token:
        print("SMART_API_TOKEN and a Hostinger ecommerce API token are required", file=sys.stderr)
        return 2
    units_base = os.environ.get("SMART_API_BASE") or "https://api.example.com/v1"
    units = units_sync.UnitsApi(units_base, units_token)
    hostinger = HostingerApi(hostinger_token, args.store_id, pace=max(0.0, args.pause))
    state_path = Path(args.state or os.environ.get("HOSTINGER_SYNC_STATE") or DEFAULT_STATE)
    if args.catalog_batch:
        try:
            report = run_catalog_batch(units, hostinger, apply=apply, batch_size=args.batch_size, image_limit=image_limit)
        except Exception as exc:  # noqa: BLE001
            print(f"catalog batch failed: {type(exc).__name__}", file=sys.stderr)
            return 1
        if args.report:
            Path(args.report).write_text(json.dumps(report, indent=2, sort_keys=True), encoding="utf-8")
        for problem in report["errors"][:3]:
            ops_alerts.alert("hostinger-sync",
                             f"unit {problem['unit_id']} needs reconciliation: {problem['error']}",
                             key=f"hostinger-catalog:{problem['unit_id']}:{problem['error']}")
        for cat in sorted({u["category_id"] for u in report["unmapped_categories"]}):
            ids = [u["unit_id"] for u in report["unmapped_categories"] if u["category_id"] == cat]
            ops_alerts.alert("hostinger-sync",
                             f"eBay category {cat or '(none)'} has no row in category_map (units {', '.join(ids[:8])}); "
                             "add ebay_category_id -> Hostinger collection so these products get categorized",
                             key=f"category-map:{cat or 'none'}")
        print(json.dumps(report, sort_keys=True))
        return 1 if report["errors"] else 0
    if args.unit_id:
        if not args.unit_id.isdecimal():
            print("--unit-id must be a numeric inventory ID", file=sys.stderr)
            return 2
        try:
            report = sync_one_linked_unit(units, hostinger, args.unit_id, apply=apply, image_limit=image_limit)
        except Exception as e:  # noqa: BLE001  never blindly retry an uncertain remote write
            report = {"unit_id": args.unit_id, "apply": apply,
                      "errors": [f"one_unit_sync_failed_{type(e).__name__}_reconcile_before_retry"]}
        if args.report:
            Path(args.report).write_text(json.dumps(report, indent=2, sort_keys=True), encoding="utf-8")
        print(json.dumps(report, sort_keys=True))
        return 1 if report.get("errors") else 0
    try:
        rows = list(units.iter_units())
        products = hostinger.list_products()
        summaries = [] if args.skip_orders or args.unit_id else hostinger.list_captured_orders()
        orders = [] if args.skip_orders or args.unit_id else _resolve_order_details(hostinger, summaries)
    except Exception as e:  # noqa: BLE001
        print(f"load failed: {e}", file=sys.stderr)
        return 1

    combined: Dict[str, Any] = {"apply": apply, "store_id": args.store_id}
    errors = 0
    if not args.skip_orders and not args.unit_id:
        order_report = run_order_sync(orders, rows, units, state_path=state_path, apply=apply)
        combined["orders"] = {k: v for k, v in order_report.items() if k != "lines"}
        errors += len(order_report.get("errors") or [])
        # Re-fetch is intentionally avoided; run_order_sync mutates its row copies enough for same-run product sync.
    if not args.skip_products:
        if apply:
            print("Hostinger live synchronization is disabled; use the reviewed catalog adapter", file=sys.stderr)
            return 2
        rows = list(units.iter_units())
        product_report = run_product_sync(rows, products, hostinger, units, state_path=state_path, apply=False, create_missing=args.create_missing, upload_images=not args.no_images, pause=args.pause)
        combined["products"] = {k: v for k, v in product_report.items() if k != "actions"}
        errors += len(product_report.get("errors") or [])
    if args.report:
        Path(args.report).write_text(json.dumps(combined, indent=2, sort_keys=True), encoding="utf-8")
    print(json.dumps(combined, sort_keys=True))
    return 1 if errors else 0


if __name__ == "__main__":
    raise SystemExit(main())
