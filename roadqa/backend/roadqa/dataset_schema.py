from __future__ import annotations

from typing import Any


def to_mapping(value: Any) -> dict[str, Any]:
    if isinstance(value, dict):
        return value
    dump = getattr(value, "model_dump", None)
    if callable(dump):
        result = dump(mode="json", exclude_none=True)
        if isinstance(result, dict):
            return result
    if hasattr(value, "__dict__"):
        return vars(value)
    raise ValueError("Dataset schema is not a mapping or SDK model")


def schema_categories(schema: Any) -> dict[str, dict[str, Any]]:
    """Read category IDs and names from Segments.ai task_attributes.categories."""
    data = to_mapping(schema)
    task_attributes = data.get("task_attributes")
    if task_attributes is None and "categories" in data:
        task_attributes = data
    if not isinstance(task_attributes, dict):
        raise ValueError("Dataset schema has no task_attributes object")

    categories = task_attributes.get("categories")
    if not isinstance(categories, list):
        raise ValueError("Dataset schema task_attributes.categories must be a list")

    result: dict[str, dict[str, Any]] = {}
    seen_names: set[str] = set()
    for category in categories:
        if not isinstance(category, dict):
            raise ValueError("Dataset schema category entries must be objects")
        category_id = category.get("id")
        name = category.get("name")
        if category_id is None or not isinstance(name, str) or not name.strip():
            raise ValueError("Each dataset category must include an id and name")
        key = str(category_id)
        if key in result or name in seen_names:
            raise ValueError("Dataset schema contains duplicate category IDs or names")
        result[key] = category
        seen_names.add(name)
    return result


def public_schema(schema: Any) -> dict[str, Any]:
    data = to_mapping(schema)
    categories = schema_categories(data)
    return {
        "categories": [
            {
                "id": category["id"],
                "name": category["name"],
                "attributes": category.get("attributes") or [],
                "link_attributes": category.get("link_attributes") or [],
                "link_category_restrictions": category.get("link_category_restrictions"),
            }
            for category in categories.values()
        ],
        "category_count": len(categories),
    }
