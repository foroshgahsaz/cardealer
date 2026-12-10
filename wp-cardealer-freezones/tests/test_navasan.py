#!/usr/bin/env python3
"""Mirrors WP_CarDealer_Navasan ArzDigital extract_rate_from_payload and convert_amount."""

from datetime import datetime, timezone


DEFAULT_ITEM = "united-states-dollar"


def normalize_asset_slug(item):
    if not item or not isinstance(item, str):
        return DEFAULT_ITEM
    item = item.strip()
    lower = item.lower()
    legacy = {
        "usd": "united-states-dollar",
        "usd_sell": "united-states-dollar",
        "usd_buy": "united-states-dollar",
        "usdt_irt": "tether",
    }
    if lower in legacy:
        return legacy[lower]
    if item.upper() == "USD":
        return "united-states-dollar"
    return item


def price_to_toman(price, unit):
    try:
        price_f = float(price)
    except (TypeError, ValueError):
        return 0.0
    if price_f <= 0:
        return 0.0
    unit = (unit or "").strip()
    if unit in ("ریال", "rial", "IRR") or unit.lower() in ("rial", "irr"):
        return price_f / 10
    return price_f


def extract_rate_from_arzdigital_payload(data, slug):
    result = {
        "rate": 0.0,
        "item": slug,
        "name": "",
        "date": "",
        "timestamp": 0,
    }
    if not isinstance(data, dict) or not isinstance(data.get("data"), dict):
        return result
    assets = data["data"]
    match = assets.get(slug)
    if not isinstance(match, dict) or match.get("price_irt") is None:
        return result
    rate = round(float(match["price_irt"]))
    if rate <= 0:
        return result
    updated_at = match.get("updated_at") or ""
    name = match.get("display_name") or match.get("name") or ""
    ts = 0
    if updated_at:
        ts = int(
            datetime.fromisoformat(updated_at.replace("Z", "+00:00"))
            .replace(tzinfo=timezone.utc)
            .timestamp()
        )
    result.update(
        rate=float(rate),
        name=name,
        date=updated_at,
        timestamp=ts,
    )
    return result


def extract_rate_from_payload(data, item=DEFAULT_ITEM):
    slug = normalize_asset_slug(item)
    parsed = extract_rate_from_arzdigital_payload(data, slug)
    if parsed["rate"] > 0:
        return parsed
    return {"rate": 0.0, "item": slug}


def convert_amount(usd, rate):
    try:
        usd_f = float(usd)
        rate_f = float(rate)
    except (TypeError, ValueError):
        return 0.0 if not isinstance(usd, (int, float)) else float(usd)
    if rate_f <= 0:
        return usd_f
    return float(round(usd_f * rate_f))


def assert_same(expected, actual, message):
    if expected != actual:
        raise AssertionError(f"{message}\n  expected: {expected!r}\n  actual:   {actual!r}")


sample = {
    "status": "success",
    "data": {
        "united-states-dollar": {
            "symbol": "USD",
            "display_name": "دلار آمریکا",
            "price_irt": 200500,
            "updated_at": "2026-11-30T10:48:58.000Z",
        }
    },
}

parsed = extract_rate_from_payload(sample, "united-states-dollar")
assert_same(200500.0, parsed["rate"], "extracts price_irt for united-states-dollar")
assert_same("united-states-dollar", parsed["item"], "keeps slug")
assert_same("دلار آمریکا", parsed["name"], "uses display_name")

assert_same(200500.0, price_to_toman(200500, "تومان"), "keeps Toman prices as-is")
assert_same(85900.0, price_to_toman(859000, "ریال"), "converts Rial prices to Toman")
assert_same(5012500000.0, convert_amount(25000, 200500), "converts 25000 USD at 200500 Toman")

print("\nAll ArzDigital conversion tests passed")