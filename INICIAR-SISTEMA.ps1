$ErrorActionPreference = 'Stop'
$projectPath = $PSScriptRoot
Set-Location -LiteralPath $projectPath
$phpPath = Join-Path $projectPath '.tools/php/php.exe'
$mysqlPath = Join-Path $projectPath '.tools/mysql/mysql-8.4.13-winx64/bin/mysqld.exe'
if (!(Test-Path -LiteralPath $phpPath) -or !(Test-Path -LiteralPath $mysqlPath) -or !(Test-Path -LiteralPath (Join-Path $projectPath 'config/clinic.php'))) { throw 'Os runtimes locais e a configuração devem existir. Consulte README.md.' }
function Test-LocalPort([int]$Port) { $connection = New-Object System.Net.Sockets.TcpClient; try { $connection.Connect('127.0.0.1',$Port); return $true } catch { return $false } finally { $connection.Dispose() } }
if (!(Test-LocalPort 3308)) {
  $dataPath = Join-Path $projectPath '.tools/mysql-data'
  if (!(Test-Path -LiteralPath $dataPath)) { throw 'Banco local não inicializado.' }
  $mysqlArgs = @('--no-defaults', ('--basedir="' + (Split-Path -Parent (Split-Path -Parent $mysqlPath)) + '"'), ('--datadir="' + $dataPath + '"'), '--bind-address=127.0.0.1','--port=3308','--mysqlx=OFF','--skip-log-bin','--console')
  $mysqlProcess = Start-Process -FilePath $mysqlPath -ArgumentList $mysqlArgs -WorkingDirectory $projectPath -WindowStyle Hidden -PassThru -RedirectStandardOutput '.tools/mysql-out.log' -RedirectStandardError '.tools/mysql-error.log'
  $mysqlProcess.Id | Set-Content -LiteralPath '.tools/mysql.pid'
  for ($attempt=0; $attempt -lt 40 -and !(Test-LocalPort 3308); $attempt++) { Start-Sleep -Milliseconds 250 }
}
if (!(Test-LocalPort 3308)) { throw 'MySQL local não iniciou. Consulte .tools/mysql-error.log.' }
$localConfigCheck = '$c = require "config/clinic.php"; exit(($c["environment"] ?? "") === "development" && in_array($c["db"]["host"], ["127.0.0.1", "localhost"], true) ? 0 : 1);'
"<?php $localConfigCheck" | & $phpPath
if ($LASTEXITCODE -ne 0) { throw 'A atualização local requer uma configuração de desenvolvimento com banco local.' }
& $phpPath -d "extension_dir=$projectPath/.tools/php/ext" -d extension=pdo_mysql scripts/migrate.php
if ($LASTEXITCODE -ne 0) { throw 'Falha ao atualizar o banco local. Veja a mensagem da migration acima.' }
if (!(Test-LocalPort 4173)) {
  $extPath = Join-Path $projectPath '.tools/php/ext'
  $phpArgs = @('-d', ('extension_dir="' + $extPath + '"'), '-d','extension=pdo_mysql','-d','extension=mbstring','-d','extension=sodium','-d','extension=openssl','-d','extension=fileinfo','-d','extension=gd','-d','upload_max_filesize=10M','-d','post_max_size=12M','-d','display_errors=0','-S','127.0.0.1:4173','-t','public_html')
  $phpProcess = Start-Process -FilePath $phpPath -ArgumentList $phpArgs -WorkingDirectory $projectPath -WindowStyle Hidden -PassThru -RedirectStandardOutput '.tools/php-preview.log' -RedirectStandardError '.tools/php-preview-error.log'
  $phpProcess.Id | Set-Content -LiteralPath '.tools/php-preview.pid'
  for ($attempt=0; $attempt -lt 40 -and !(Test-LocalPort 4173); $attempt++) { Start-Sleep -Milliseconds 250 }
}
$response = Invoke-RestMethod 'http://127.0.0.1:4173/api/clinic.php?r=auth/session'
if (!$response.ok -or $response.data.environment -ne 'development') { throw 'A porta 4173 não respondeu como o sistema local de desenvolvimento.' }
Write-Output 'Sistema ativo em http://127.0.0.1:4173/sistema/ (somente neste computador).'
