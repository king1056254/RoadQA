"""Read-only integration with the official Segments.ai Python SDK.

Compliance posture (see docs/SEGMENTS_INTEGRATION.md):
- Talks to Segments.ai ONLY through the official Python SDK / REST API, using the user's own API key.
- Never scrapes, embeds, automates or injects into the Segments.ai web editor.
- The browser only ever shows RoadQA's own pages. Links to Segments.ai open in a separate tab.

"""
from __future__ import annotations
import os, time
from typing import Any
from .dataset_schema import public_schema, to_mapping


class SegmentsUnavailable(RuntimeError):
    pass


class SegmentsAPIError(RuntimeError):
    def __init__(self, message: str, status_code: int = 502):
        super().__init__(message)
        self.status_code = status_code


class SegmentsAdapter:
    def __init__(self, api_key: str | None = None, min_interval_s: float = 0.5, client: Any = None):
        if client is not None:
            self._client = client
            self._min = min_interval_s
            self._last = 0.0
            return
        key = api_key or os.environ.get("SEGMENTS_API_KEY")
        if not key:
            raise SegmentsUnavailable("No API key configured")
        try:
            from segments import SegmentsClient  # official SDK
        except ImportError as e:
            raise SegmentsUnavailable("segments-ai SDK not installed") from e
        self._client = SegmentsClient(key)
        self._min = min_interval_s
        self._last = 0.0

    def _throttle(self):
        wait = self._min - (time.monotonic() - self._last)
        if wait > 0:
            time.sleep(wait)
        self._last = time.monotonic()

    def _invoke(self, method: str, *args, **kwargs):
        from segments.exceptions import APILimitError, SegmentsError

        self._throttle()
        try:
            return getattr(self._client, method)(*args, **kwargs)
        except APILimitError as e:
            raise SegmentsAPIError("Segments.ai API rate limit reached; retry after a delay", 503) from e
        except SegmentsError as e:
            raise SegmentsAPIError(
                f"Segments.ai API request failed ({type(e).__name__})"
            ) from e

    def dataset(self, name: str):
        return self._invoke("get_dataset", name)

    def dataset_schema(self, name: str) -> dict[str, Any]:
        dataset = self.dataset(name)
        return public_schema(dataset)

    def samples(self, dataset: str, **kw):
        return self._invoke("get_samples", dataset, **kw)

    def label(self, sample_uuid: str, labelset: str = "ground-truth"):
        return self._invoke("get_label", sample_uuid, labelset)

    @staticmethod
    def label_mapping(label: Any) -> dict[str, Any]:
        return to_mapping(label)
