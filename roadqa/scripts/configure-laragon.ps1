$ErrorActionPreference = 'Stop'
$repositoryRoot = Split-Path -Parent $PSScriptRoot
$configPath = Join-Path $repositoryRoot 'frontend\app\config.local.php'
$laragonRoot = Split-Path -Parent (Split-Path -Parent $repositoryRoot)
$storageDirectory = Join-Path $laragonRoot 'data\roadqa'

if (Test-Path -LiteralPath $configPath) {
    throw "Local config already exists and was not changed: $configPath"
}

function New-UrlSafeToken([int]$ByteCount) {
    $bytes = New-Object byte[] $ByteCount
    $generator = [System.Security.Cryptography.RandomNumberGenerator]::Create()
    try {
        $generator.GetBytes($bytes)
    } finally {
        $generator.Dispose()
    }
    return [Convert]::ToBase64String($bytes).TrimEnd('=').Replace('+', '-').Replace('/', '_')
}

New-Item -ItemType Directory -Path $storageDirectory -Force | Out-Null
$storagePathForPhp = $storageDirectory.Replace('\', '/')
$config = @"
<?php
declare(strict_types=1);

return [
    'ROADQA_DB_DRIVER' => 'sqlite',
    'ROADQA_STORAGE_DIR' => '$storagePathForPhp',
    'ROADQA_APP_SECRET' => '$(New-UrlSafeToken 48)',
    'ROADQA_ENGINE_URL' => 'http://127.0.0.1:8000',
    'ROADQA_ENGINE_TOKEN' => '$(New-UrlSafeToken 48)',
    'ROADQA_ADMIN_EMAIL' => '',
    'ROADQA_MAIL_HOST' => 'smtp.gmail.com',
    'ROADQA_MAIL_PORT' => '587',
    'ROADQA_MAIL_USERNAME' => '',
    'ROADQA_MAIL_PASSWORD' => '',
];
"@
[System.IO.File]::WriteAllText(
    $configPath,
    $config,
    [System.Text.UTF8Encoding]::new($false)
)
Write-Output 'Created a private Laragon SQLite config and storage folder.'
Write-Output 'Local .test/localhost requests use config.local.php; deployment packages exclude it.'
