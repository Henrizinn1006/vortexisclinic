$ErrorActionPreference = 'Stop'
$projectPath = Split-Path -Parent $PSScriptRoot
$releasePath = Join-Path $projectPath 'release'
$stagePath = Join-Path $releasePath ('hostinger-' + (Get-Date -Format 'yyyyMMdd-HHmmss'))
New-Item -ItemType Directory -Path $stagePath -Force | Out-Null
Copy-Item -LiteralPath (Join-Path $projectPath 'public_html'),(Join-Path $projectPath 'server') -Destination $stagePath -Recurse
New-Item -ItemType Directory -Path (Join-Path $stagePath 'config') | Out-Null
Copy-Item -LiteralPath (Join-Path $projectPath 'config/contact.example.php') -Destination (Join-Path $stagePath 'config')
Copy-Item -LiteralPath (Join-Path $projectPath 'config/clinic.example.php'),(Join-Path $projectPath 'config/billing.example.php') -Destination (Join-Path $stagePath 'config')
Copy-Item -LiteralPath (Join-Path $projectPath 'migrations'),(Join-Path $projectPath 'scripts') -Destination $stagePath -Recurse
Copy-Item -LiteralPath (Join-Path $projectPath 'docs/sistema/PAGAMENTOS.md') -Destination $stagePath
Copy-Item -LiteralPath (Join-Path $projectPath 'docs/sistema/ENTREGA.md') -Destination $stagePath
Copy-Item -LiteralPath (Join-Path $projectPath 'docs/sistema/PWA.md') -Destination $stagePath
Copy-Item -LiteralPath (Join-Path $projectPath 'docs/HOSTINGER.md') -Destination $stagePath
Copy-Item -LiteralPath (Join-Path $projectPath 'docs/aesthetics') -Destination $stagePath -Recurse
Copy-Item -LiteralPath (Join-Path $projectPath 'docs/physio') -Destination $stagePath -Recurse
Copy-Item -LiteralPath (Join-Path $projectPath 'docs/nutrition') -Destination $stagePath -Recurse
Copy-Item -LiteralPath (Join-Path $projectPath 'docs/dental') -Destination $stagePath -Recurse
Copy-Item -LiteralPath (Join-Path $projectPath 'docs/speech') -Destination $stagePath -Recurse
Copy-Item -LiteralPath (Join-Path $projectPath 'docs/occupational') -Destination $stagePath -Recurse
Copy-Item -LiteralPath (Join-Path $projectPath 'docs/management') -Destination $stagePath -Recurse
Copy-Item -LiteralPath (Join-Path $projectPath 'docs/medical') -Destination $stagePath -Recurse
Copy-Item -LiteralPath (Join-Path $projectPath 'docs/vet') -Destination $stagePath -Recurse
Copy-Item -LiteralPath (Join-Path $projectPath 'docs/planos') -Destination $stagePath -Recurse
Copy-Item -LiteralPath (Join-Path $projectPath 'docs/PRODUTOS.md') -Destination $stagePath
$archivePath = $stagePath + '.zip'
# ZipFile inclui .htaccess; não inclui configurações privadas, testes ou runtimes.
Add-Type -AssemblyName System.IO.Compression.FileSystem
[System.IO.Compression.ZipFile]::CreateFromDirectory($stagePath, $archivePath)
Write-Output $archivePath
