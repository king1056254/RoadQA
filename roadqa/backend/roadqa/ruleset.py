from __future__ import annotations
import json
from functools import lru_cache
from pathlib import Path

RULESET_PATH = Path(__file__).parent / "rules" / "ruleset.json"
TRUE = {True, "yes", "true", "Yes", "YES"}
FALSE = {False, "no", "false", "No", "NO"}


@lru_cache(maxsize=1)
def load_ruleset(path: str | None = None) -> dict:
    with open(path or RULESET_PATH, encoding="utf-8") as f:
        return json.load(f)


def is_yesno(v) -> bool:
    try:
        return v in TRUE or v in FALSE
    except TypeError:
        return False


def get_class(ruleset: dict, category: str) -> dict | None:
    return ruleset["classes"].get(category)
