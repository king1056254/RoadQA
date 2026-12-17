# Segments.ai integration and data handling

RoadQA is a separate local web app. It uses the official `segments-ai` Python SDK for read-only access. It does not scrape, embed, control, or modify the Segments.ai editor.

## API-key setup (Windows PowerShell)

Set the key in the same terminal that starts the backend:

```powershell
Set-Location 'C:\path\to\roadqa\backend'
$env:SEGMENTS_API_KEY = 'your-Segments.ai-key'
python -m uvicorn roadqa.api:app --host 127.0.0.1 --port 8000
```

The key is never submitted by the HTML page or returned by the API. For a persistent or shared deployment, use an OS credential store or a protected environment configuration rather than committing a key.

## Schema and payload facts

- The installed SDK defines `Dataset.task_attributes.categories` as category objects with explicit `id`, `name`, `attributes`, `link_attributes`, and link-category restrictions. RoadQA uses these explicit IDs/names; it never infers names from annotation attributes or category order.
- The SDK category model does not declare annotation geometry types. RoadQA records every geometry type observed for each category in the label and compares it to the supplied manual only after the actual category name is obtained from schema.
- The supplied label has no category schema. Category ID 1 has 25 cuboid and 15 polyline tracks. The 15 polylines carry traffic-light fields but have `is_link=No` and no `link_object_id`. The manual says traffic lights are cuboids; if the dataset schema maps ID 1 to `traffic_light`, these polylines are errors. RoadQA will not make that classification using the old inferred map.
- The supplied label contains 22 curb links with raw `lane_line_passable=no`. The manual says `passable` applies only to lane-line links, while curb/road-edge links carry only `lane_line_side`. These are confirmed rule failures. The serialized label proves the field is annotation link data; without the SDK schema or editor event history, it does not identify which upstream component authored it.
- Sample URLs are excluded from public context and should not be logged or persisted.

## API status and limitations

The local SDK installation was inspected and confirms the methods `get_dataset(dataset_identifier)`, `get_samples(dataset_identifier, ...)`, and `get_label(sample_uuid, labelset, ...)`. API route behavior is tested with fake SDK clients and upload requests. No credentials were available, so live API permissions, rate limits, dataset-specific schema, and payload access remain unverified. RoadQA does not claim live Segments.ai integration is fully validated.

The backend binds to `127.0.0.1` in the documented Windows launch command. Use of correction write-back is not implemented; correction proposals and approvals remain local audit records and never mutate source annotations.
