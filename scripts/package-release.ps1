param(
    [Parameter(Mandatory = $true)] [string]$OutputDirectory,
    [string]$Tag
)

$ErrorActionPreference = 'Stop'
$sourceRoot = Split-Path -Parent $PSScriptRoot
$main = Get-Content -Raw -LiteralPath (Join-Path $sourceRoot 'uvu-softland-products.php')
$versionMatch = [regex]::Match($main, '(?m)^\s*\* Version: ((?:0|[1-9][0-9]*)(?:\.(?:0|[1-9][0-9]*)){2})[^\S\r\n]*\r?$')
if (!$versionMatch.Success) { throw 'El plugin requiere una versión estable de tres componentes.' }
$version = $versionMatch.Groups[1].Value
if ($Tag -and $Tag -cne "v$version") { throw "La etiqueta $Tag no coincide con la versión $version del plugin." }

$archiveName = "uvu-integracion-softland-woocommerce-$version.zip"
$outputRoot = (New-Item -ItemType Directory -Path $OutputDirectory -Force).FullName
$archivePath = Join-Path $outputRoot $archiveName
if (Test-Path -LiteralPath $archivePath) { throw "Ya existe $archivePath." }

$files = @(
    'README.md',
    'CHANGELOG.md',
    'uvu-softland-products.php',
    'assets/admin.css',
    'assets/checkout-document.css',
    'assets/checkout-document.js',
    'assets/checkout-document-block.js',
    'assets/customers.css',
    'assets/customers.js',
    'assets/warehouses.js',
    'assets/menu.css',
    'assets/uvu-menu.png',
    'includes/class-uvu-customers-admin.php',
    'includes/class-uvu-checkout-document.php',
    'includes/class-uvu-customers.php',
    'includes/class-uvu-plugin-updates.php',
    'includes/class-uvu-sales.php',
    'includes/class-uvu-sales-history.php',
    'includes/class-uvu-products-admin.php',
    'includes/class-uvu-products-api.php',
    'includes/class-uvu-products-view.php'
)

Add-Type -AssemblyName System.IO.Compression.FileSystem
$temporary = Join-Path $outputRoot ([guid]::NewGuid().ToString('N') + '.tmp')
try {
    $archive = [IO.Compression.ZipFile]::Open($temporary, 'Create')
    try {
        foreach ($file in $files) {
            $source = Join-Path $sourceRoot $file
            $entry = "uvu-softland-products/$file"
            [void][IO.Compression.ZipFileExtensions]::CreateEntryFromFile($archive, $source, $entry, 'Optimal')
        }
    } finally {
        $archive.Dispose()
    }
    [IO.File]::Move($temporary, $archivePath)
} finally {
    if (Test-Path -LiteralPath $temporary) { [IO.File]::Delete($temporary) }
}
Write-Output $archivePath
