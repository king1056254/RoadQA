<?php
declare(strict_types=1);

function roadqa_validate_with_engine(array $request): array
{
    if (!isset($request['annotations']) || !is_array($request['annotations'])) {
        throw new InvalidArgumentException('QA input must be JSON with an annotations array.');
    }
    return roadqa_engine_request('POST', '/api/validate', $request);
}

function roadqa_engine_base(): string
{
    $base = rtrim(roadqa_env('ROADQA_ENGINE_URL', 'http://127.0.0.1:8000') ?? '', '/');
    $parts = parse_url($base);
    if (!$parts || !in_array($parts['scheme'] ?? '', ['http', 'https'], true)
        || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
        throw new RuntimeException('ROADQA_ENGINE_URL must be an absolute HTTP(S) URL without credentials.');
    }
    $host = strtolower((string)$parts['host']);
    if (($parts['scheme'] ?? '') !== 'https' && !in_array($host, ['127.0.0.1', 'localhost'], true)) {
        throw new RuntimeException('ROADQA_ENGINE_URL must use HTTPS except for a localhost development service.');
    }
    return $base;
}

function roadqa_engine_token(): string
{
    $token = roadqa_env('ROADQA_ENGINE_TOKEN', '') ?? '';
    if (preg_match('/\A[A-Za-z0-9._~-]{32,}\z/', $token) !== 1) {
        throw new RuntimeException('Set ROADQA_ENGINE_TOKEN to the shared server-side token (at least 32 URL-safe characters).');
    }
    return $token;
}

function roadqa_engine_request(string $method, string $path, ?array $payload = null): array
{
    $report = roadqa_engine_json_request($method, $path, $payload);
    if (!isset($report['findings']) || !is_array($report['findings'])) {
        throw new RuntimeException('The validation engine response is not a RoadQA report.');
    }
    return $report;
}

function roadqa_engine_json_request(string $method, string $path, ?array $payload = null): array
{
    $base = roadqa_engine_base();
    $body = $payload === null ? '' : json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    $headers = "Accept: application/json\r\nAuthorization: Bearer " . roadqa_engine_token() . "\r\n";
    if ($payload !== null) {
        $headers .= "Content-Type: application/json\r\n";
    }
    $context = stream_context_create([
        'http' => [
            'method' => $method,
            'header' => $headers,
            'content' => $body,
            'timeout' => 300,
            'ignore_errors' => true,
            'follow_location' => 0,
        ],
    ]);
    $response = @file_get_contents($base . $path, false, $context);
    $responseHeaders = $http_response_header ?? [];
    if (!is_string($response)) {
        throw new RuntimeException('Could not reach the private RoadQA validation engine.');
    }
    $status = 0;
    foreach ($responseHeaders as $header) {
        if (preg_match('/^HTTP\/\S+\s+(\d{3})/', $header, $matches) === 1) {
            $status = (int)$matches[1];
        }
    }
    try {
        $payload = json_decode($response, true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $error) {
        throw new RuntimeException('The validation engine returned an unreadable response.', 0, $error);
    }
    if ($status < 200 || $status >= 300) {
        $detail = is_array($payload) && isset($payload['detail']) && is_string($payload['detail'])
            ? $payload['detail']
            : 'RoadQA engine returned HTTP ' . $status . '.';
        throw new RuntimeException($detail);
    }
    if (!is_array($payload)) {
        throw new RuntimeException('The RoadQA engine returned an unexpected JSON response.');
    }
    return $payload;
}

function roadqa_validate_uploaded_label(
    string $labelPath,
    string $labelName,
    ?string $samplePath,
    ?string $sampleName,
    ?string $dataset,
    ?int $batch
): array {
    if (!extension_loaded('curl')) {
        throw new RuntimeException('Enable the PHP cURL extension to upload a label for validation.');
    }
    $query = [];
    if ($dataset !== null && $dataset !== '') {
        $query['dataset'] = $dataset;
    }
    if ($batch !== null) {
        $query['batch'] = $batch;
    }
    $url = roadqa_engine_base() . '/api/validate-label';
    if ($query) {
        $url .= '?' . http_build_query($query);
    }
    $fields = [
        'label' => new CURLFile($labelPath, 'application/json', basename($labelName)),
    ];
    if ($samplePath !== null && $sampleName !== null) {
        $fields['sample'] = new CURLFile($samplePath, 'application/json', basename($sampleName));
    }
    $handle = curl_init($url);
    if ($handle === false) {
        throw new RuntimeException('Could not initialize the private validation request.');
    }
    curl_setopt_array($handle, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $fields,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_TIMEOUT => 600,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_HTTPHEADER => [
            'Accept: application/json',
            'Authorization: Bearer ' . roadqa_engine_token(),
        ],
    ]);
    $response = curl_exec($handle);
    $curlError = curl_error($handle);
    $status = (int)curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    if (!is_string($response)) {
        throw new RuntimeException('Could not reach the private validation engine: ' . $curlError);
    }
    try {
        $report = json_decode($response, true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $error) {
        throw new RuntimeException('The validation engine returned an unreadable response.', 0, $error);
    }
    if ($status < 200 || $status >= 300) {
        $detail = is_array($report) && isset($report['detail']) && is_string($report['detail'])
            ? $report['detail']
            : 'Validation engine returned HTTP ' . $status . '.';
        throw new RuntimeException($detail);
    }
    if (!is_array($report) || !isset($report['findings']) || !is_array($report['findings'])) {
        throw new RuntimeException('The validation engine response is not a RoadQA report.');
    }
    return $report;
}

function roadqa_store_report(
    PDO $db,
    int $actorId,
    array $report,
    ?int $workItemId = null,
    string $sourceType = 'engine',
    string $sourceLabel = ''
): int
{
    $statement = $db->prepare(
        'INSERT INTO qa_reports(work_item_id, created_by, source_type, source_label, verdict, report_json, created_at)
         VALUES(:work_item_id, :created_by, :source_type, :source_label, :verdict, :report_json, :created_at)'
    );
    $statement->execute([
        ':work_item_id' => $workItemId,
        ':created_by' => $actorId,
        ':source_type' => $sourceType,
        ':source_label' => $sourceLabel,
        ':verdict' => (string)($report['verdict'] ?? 'NOT IMPLEMENTED'),
        ':report_json' => json_encode($report, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
        ':created_at' => roadqa_now(),
    ]);
    return (int)$db->lastInsertId();
}

function roadqa_get_report(PDO $db, int $reportId): ?array
{
    $statement = $db->prepare(
        'SELECT q.*, u.display_name AS created_by_name FROM qa_reports q
         JOIN users u ON u.id = q.created_by WHERE q.id = :id'
    );
    $statement->execute([':id' => $reportId]);
    $row = $statement->fetch();
    if (!$row) {
        return null;
    }
    $report = json_decode($row['report_json'], true, 512, JSON_THROW_ON_ERROR);
    return [
        'id' => (int)$row['id'],
        'work_item_id' => $row['work_item_id'] === null ? null : (int)$row['work_item_id'],
        'created_at' => $row['created_at'],
        'created_by_name' => $row['created_by_name'] ?? '',
        'source_type' => $row['source_type'] ?? 'engine',
        'source_label' => $row['source_label'] ?? '',
        'verdict' => $row['verdict'],
        'report' => $report,
    ];
}
