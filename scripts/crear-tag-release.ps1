[CmdletBinding()]
param(
    [switch]$Publicar
)

$ErrorActionPreference = 'Stop'
$repo = Split-Path -Parent $PSScriptRoot

function Invoke-ReleaseGit {
    param([Parameter(Mandatory)] [string[]]$GitArgs)

    & git -C $repo @GitArgs
    if ($LASTEXITCODE -ne 0) {
        throw "Git no pudo completar: git $($GitArgs -join ' ')."
    }
}

function Get-PluginVersion {
    param([Parameter(Mandatory)] [string]$Revision)

    $header = Invoke-ReleaseGit -GitArgs @('show', "${Revision}:uvu-softland-products.php")
    $match = [regex]::Match(($header -join "`n"), '(?m)^\s*\* Version: ((?:0|[1-9][0-9]*)(?:\.(?:0|[1-9][0-9]*)){2})[^\S\r\n]*\r?$')
    if (!$match.Success) {
        throw "El plugin en $Revision debe tener una version estable con el formato X.Y.Z."
    }
    $match.Groups[1].Value
}

Invoke-ReleaseGit -GitArgs @('fetch', 'origin', '--tags')
$releaseCommit = Invoke-ReleaseGit -GitArgs @('rev-parse', '--verify', 'refs/remotes/origin/release^{commit}')
$version = Get-PluginVersion -Revision $releaseCommit
$developVersion = Get-PluginVersion -Revision 'origin/develop'
if ($version -ne $developVersion) {
    throw "origin/release tiene la version $version y origin/develop tiene la $developVersion. Fusiona el PR antes de crear el tag."
}

$tag = "v$version"
$tagRef = "refs/tags/$tag"
if (Invoke-ReleaseGit -GitArgs @('tag', '--list', $tag)) {
    $tagCommit = Invoke-ReleaseGit -GitArgs @('rev-parse', '--verify', "${tagRef}^{commit}")
    if ($tagCommit -ne $releaseCommit) {
        throw "El tag $tag ya apunta a otro commit. Revisa el tag y la version del plugin."
    }
    Write-Output "El tag $tag ya existe en el commit correcto de origin/release."
} else {
    Invoke-ReleaseGit -GitArgs @('tag', '-a', $tag, $releaseCommit, '-m', "Plugin UVU $version")
    Write-Output "Tag $tag creado en el commit $releaseCommit de origin/release."
}

if ($Publicar) {
    Invoke-ReleaseGit -GitArgs @('push', 'origin', $tagRef)
    Write-Output 'Tag enviado a GitHub. Revisa el workflow Preparar version del plugin en Actions.'
} else {
    Write-Output 'Para subir el tag a GitHub, vuelve a ejecutar el script con -Publicar.'
}
