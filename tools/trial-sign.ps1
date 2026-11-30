param(
    [Parameter(Mandatory=$true)][string]$Packet,
    [Parameter(Mandatory=$true)][string]$ExpectedSha256,
    [Parameter(Mandatory=$true)][string]$Authority,
    [Parameter(Mandatory=$true)][string]$Pin,
    [Parameter(Mandatory=$true)][string]$PrivateKey,
    [Parameter(Mandatory=$true)][string]$Out,
    [switch]$Fixture
)
$ErrorActionPreference = 'Stop'
$tool = Join-Path $PSScriptRoot 'supervised-trial.php'
$mode = if ($Fixture) { 'yes' } else { 'no' }
& php $tool inspect $Packet --expect-sha256 $ExpectedSha256 --fixture $mode
if ($LASTEXITCODE -ne 0) { throw 'Packet inspection failed' }
$approval = Read-Host 'Copy the displayed APROBAR phrase only after individual corpus/budget approval'
$secret = Read-Host 'Encrypted private key passphrase' -AsSecureString
$pointer = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($secret)
$previousEncoding = $OutputEncoding
try {
    $OutputEncoding = New-Object System.Text.UTF8Encoding($false)
    $plain = [Runtime.InteropServices.Marshal]::PtrToStringBSTR($pointer)
    $plain | & php $tool sign $Packet --expect-sha256 $ExpectedSha256 --fixture $mode --authority $Authority --pin $Pin --key $PrivateKey --out $Out --approval $approval
    if ($LASTEXITCODE -ne 0) { throw 'Signing failed; no authorization is assumed' }
} finally {
    $plain = $null
    [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($pointer)
    $OutputEncoding = $previousEncoding
    $secret.Dispose()
}
