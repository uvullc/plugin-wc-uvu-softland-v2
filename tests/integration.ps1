param(
    [Parameter(Mandatory)][string]$Root,
    [Parameter(Mandatory)][string]$Baseline,
    [Parameter(Mandatory)][string]$Candidate,
    [string]$Php='php',
    [string[]]$PhpArgs=@()
)
$ErrorActionPreference='Stop'
$Root=(Resolve-Path $Root).Path
$plugins=Join-Path $Root 'wp-content/plugins'
if ((Test-Path "$Root/wp-config.php") -or (Test-Path "$plugins/uvu-softland-products") -or
    !(Test-Path "$plugins/woocommerce/woocommerce.php")) { throw 'Se requiere copia limpia de WordPress y WooCommerce.' }
$env:UVU_M4_ROOT=$Root
New-Item -ItemType File "$Root/.uvu-m4" | Out-Null
@"
<?php
if (PHP_SAPI !== 'cli' || !getenv('UVU_M4_ROOT')) exit(1);
define('DB_NAME','uvu_m4');
define('DB_USER','root');
define('DB_PASSWORD',getenv('UVU_M4_PASSWORD') ?: '');
define('DB_HOST','127.0.0.1:56831');
define('DB_CHARSET','utf8mb4');
define('DB_COLLATE','');
define('WP_HTTP_BLOCK_EXTERNAL',true);
define('DISABLE_WP_CRON',true);
define('AUTOMATIC_UPDATER_DISABLED',true);
define('WP_SITEURL','https://m4.invalid');
define('WP_HOME','https://m4.invalid');
define('FS_METHOD','direct');
`$table_prefix=getenv('UVU_M4_PREFIX');
require __DIR__.'/wp-settings.php';
"@ | Set-Content "$Root/wp-config.php"
function Invoke-M4Phase($phase) {
    $output=& $Php @PhpArgs "$PSScriptRoot/woocommerce.php" $phase $mode
    $output | Where-Object {$_ -ne 'M4_DONE'}
    if ($LASTEXITCODE -or $output -notcontains 'M4_DONE') {throw "Error en $phase HPOS=$mode"}
}
foreach($mode in 'yes','no') {
    foreach($scenario in 'fresh','upgrade') {
        $env:UVU_M4_PREFIX='m4_'+[guid]::NewGuid().ToString('N').Substring(0,10)+'_'
        if(Test-Path "$plugins/uvu-softland-products"){
            Move-Item -LiteralPath "$plugins/uvu-softland-products" -Destination "$Root/previous-$mode-$scenario"
        }
        $zip=if($scenario -eq 'fresh'){$Candidate}else{$Baseline}
        Expand-Archive -LiteralPath $zip -DestinationPath $plugins
        Invoke-M4Phase install
        Invoke-M4Phase activate
        if($scenario -eq 'upgrade'){
            Invoke-M4Phase seed
            Move-Item -LiteralPath "$plugins/uvu-softland-products" -Destination "$Root/baseline-$mode"
            Expand-Archive -LiteralPath $Candidate -DestinationPath $plugins
        }
        Invoke-M4Phase $scenario
    }
}
