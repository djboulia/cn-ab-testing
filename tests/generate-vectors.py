#!/usr/bin/env python3
"""
Generate tests/fixtures/vectors.json: expected bucketing results computed by
an independent implementation of the scheme in includes/Bucketing.php.

Any other implementation (a JS port, a mobile SDK, the CN plugin) should
reproduce these vectors exactly. Regenerating this file is only correct if
the bucketing scheme was changed on purpose, which re-buckets every visitor.

    python3 tests/generate-vectors.py > tests/fixtures/vectors.json
"""
import hashlib
import json
import uuid

SCALE = float(0xFFFFFFFFFFFFFFF)


def hash_float(key, value, salt=""):
    digest = hashlib.sha1(f"{key}.{value}{salt}".encode("utf-8")).hexdigest()
    return int(digest[:15], 16) / SCALE


def assign(exp, vid):
    traffic = exp["traffic"]
    if traffic < 100 and (traffic <= 0 or hash_float(exp["key"], vid) >= traffic / 100):
        return None
    total = sum(v["weight"] for v in exp["variants"] if v["weight"] > 0)
    h = hash_float(exp["key"], vid, "variant")
    cumulative, last = 0.0, None
    for v in exp["variants"]:
        if v["weight"] <= 0:
            continue
        last = v["key"]
        cumulative += v["weight"] / total
        if h < cumulative:
            return v["key"]
    return last


NS = uuid.UUID("6f1c2d3e-0000-4000-8000-000000000000")
ids = [str(uuid.uuid5(NS, str(i))) for i in range(500)]

experiments = [
    {"key": "donate_cta", "traffic": 100,
     "variants": [{"key": "control", "weight": 50}, {"key": "test", "weight": 50}]},
    {"key": "hero-test", "traffic": 60,
     "variants": [{"key": "control", "weight": 50}, {"key": "test", "weight": 30}, {"key": "alt", "weight": 20}]},
    {"key": "zero_weight", "traffic": 25,
     "variants": [{"key": "control", "weight": 1}, {"key": "off", "weight": 0}, {"key": "test", "weight": 3}]},
]

hash_cases = []
for key, value, salt in [
    ("donate_cta", "3f2a9c1e-7b4d-4c2a-9e1f-0a1b2c3d4e5f", ""),
    ("donate_cta", "3f2a9c1e-7b4d-4c2a-9e1f-0a1b2c3d4e5f", "variant"),
    ("a", "b", ""),
    ("hero-test", ids[0], ""),
    ("hero-test", ids[1], "variant"),
]:
    hash_cases.append({"key": key, "value": value, "salt": salt, "hash": hash_float(key, value, salt)})

print(json.dumps({
    "scheme": "sha1(key + '.' + id + salt)[:15] / 0xFFFFFFFFFFFFFFF; traffic hash salt '', variant hash salt 'variant'",
    "hash_cases": hash_cases,
    "experiments": [
        {"experiment": exp, "assignments": {vid: assign(exp, vid) for vid in ids}}
        for exp in experiments
    ],
}, indent=1))
