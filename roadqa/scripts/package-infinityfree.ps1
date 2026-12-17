param(
    [string]$OutputPath = (Join-Path (Split-Path -Parent $PSScriptRoot) 'dist\infinityfree-upload')
)

$ErrorActionPreference = 'Stop'
$repositoryRoot = Split-Path -Parent $PSScriptRoot
$publicSource = Join-Path $repositoryRoot 'frontend\public'
$appSource = Join-Path $repositoryRoot 'frontend\app'
$configTemplate = Join-Path $appSource 'config.example.php'
$mailAutoload = Join-Path $appSource 'vendor\autoload.php'
$outputPath = [System.IO.Path]::GetFullPath($OutputPath)

if (Test-Path -LiteralPath $outputPath) {
    throw "Output folder already exists: $outputPath. Move or remove it before packaging again."
}
$publicIndex = Join-Path $publicSource 'index.php'
if (!(Test-Path -LiteralPath $publicIndex) -or !(Test-Path -LiteralPath $configTemplate)) {
    throw 'RoadQA public files or the example configuration are missing.'
}
if (!(Test-Path -LiteralPath $mailAutoload)) {
    throw 'PHPMailer is not installed. Run composer install in frontend\app before packaging.'
}

function Copy-DirectoryContents(
    [string]$Source,
    [string]$Destination,
    [string[]]$ExcludedFiles = @()
) {
    New-Item -ItemType Directory -Path $Destination -Force | Out-Null
    foreach ($item in Get-ChildItem -LiteralPath $Source -Force) {
        if (!$item.PSIsContainer -and $ExcludedFiles -contains $item.Name) {
            continue
        }
        $target = Join-Path $Destination $item.Name
        if ($item.PSIsContainer) {
            Copy-DirectoryContents -Source $item.FullName -Destination $target -ExcludedFiles $ExcludedFiles
        } else {
            Copy-Item -LiteralPath $item.FullName -Destination $target
        }
    }
}

New-Item -ItemType Directory -Path $outputPath -Force | Out-Null
Copy-DirectoryContents -Source $publicSource -Destination $outputPath

$appOutput = Join-Path $outputPath 'app'
Copy-DirectoryContents -Source $appSource -Destination $appOutput -ExcludedFiles @('config.php', 'config.local.php')
Copy-Item -LiteralPath $configTemplate -Destination (Join-Path $appOutput 'config.php')

Write-Output "InfinityFree upload files created at: $outputPath"
Write-Output 'Edit app\config.php with your MySQL details, fresh secrets, and Gmail SMTP account/app password; the admin enters their own recipient email during setup.'
