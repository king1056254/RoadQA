import unittest

from roadqa.segments_adapter import SegmentsAdapter, SegmentsAPIError


class FakeSDKClient:
    def get_dataset(self, name):
        return {
            "task_attributes": {
                "categories": [
                    {"id": 4, "name": "painted_line", "attributes": [], "link_attributes": []}
                ]
            }
        }

    def get_samples(self, dataset, **kwargs):
        return [{"uuid": "sample-4", "name": "sample"}]

    def get_label(self, sample_uuid, labelset):
        return {"attributes": {"frames": [], "links": []}}


class RateLimitedClient:
    def get_dataset(self, name):
        from segments.exceptions import APILimitError
        raise APILimitError("request limit")


class SegmentsAdapterTests(unittest.TestCase):
    def test_dataset_schema_samples_and_label_use_sdk_calls(self):
        adapter = SegmentsAdapter(client=FakeSDKClient(), min_interval_s=0)
        schema = adapter.dataset_schema("owner/dataset")
        self.assertEqual(schema["categories"][0]["id"], 4)
        self.assertEqual(schema["categories"][0]["name"], "painted_line")
        self.assertEqual(adapter.samples("owner/dataset")[0]["uuid"], "sample-4")
        self.assertEqual(adapter.label_mapping(adapter.label("sample-4"))["attributes"]["frames"], [])

    def test_rate_limit_is_reported_as_retryable_api_error(self):
        adapter = SegmentsAdapter(client=RateLimitedClient(), min_interval_s=0)
        with self.assertRaises(SegmentsAPIError) as error:
            adapter.dataset("owner/dataset")
        self.assertEqual(error.exception.status_code, 503)
        self.assertIn("rate limit", str(error.exception))


if __name__ == "__main__":
    unittest.main()
