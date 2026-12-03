@echo off
setlocal DisableDelayedExpansion
pushd "%~dp0"
if errorlevel 1 exit /b 1
set "SENTINEL_BOOTSTRAP_FILE=%~f0"
REM PowerShell stays embedded; secrets never pass through cmd.exe.
REM Todo o fluxo abaixo fica num unico bloco: o cmd ja o leu inteiro antes de executar, entao o "git merge" que o
REM instalador faz pode trocar este arquivo no meio da execucao sem quebrar o cmd (codigo 10 = reiniciar com o arquivo novo).
(
powershell.exe -NoLogo -NoProfile -ExecutionPolicy Bypass -Command "$s=[IO.File]::ReadAllText($env:SENTINEL_BOOTSTRAP_FILE); & ([scriptblock]::Create(($s -split '(?m)^# POWERSHELL_PAYLOAD\r?$',2)[1]))"
if errorlevel 10 if not errorlevel 11 (
    echo.
    echo O instalador foi atualizado pelo GitHub. Reiniciando com a versao nova...
    set "SENTINEL_NO_PULL=1"
    call "%~f0"
    set "SENTINEL_RESTARTED=1"
)
REM So um exit no bloco inteiro: dois exit em blocos aninhados perdem o codigo de saida no cmd.
set "SENTINEL_FAIL="
if errorlevel 1 if not defined SENTINEL_RESTARTED set "SENTINEL_FAIL=1"
call set "SENTINEL_EXIT=%%ERRORLEVEL%%"
if defined SENTINEL_FAIL (
    echo.
    echo ERRO: consulte a etapa e a sugestao acima.
    if not defined SENTINEL_NONINTERACTIVE pause
)
popd
call exit /b %%SENTINEL_EXIT%%
)
# POWERSHELL_PAYLOAD
# Windows PowerShell 5.1. Only this BAT is needed; helpers are temporary.
# Current lock: PHP >=8.4.1 <8.6 (Symfony/Nette), Vite 8 Node engines.
$ErrorActionPreference='Stop'
$ProgressPreference='SilentlyContinue'
[Net.ServicePointManager]::SecurityProtocol=[Net.SecurityProtocolType]::Tls12
$root=Split-Path -Parent $env:SENTINEL_BOOTSTRAP_FILE
Set-Location -LiteralPath $root
$utf8=New-Object Text.UTF8Encoding($false)
$OutputEncoding=$utf8
[Console]::OutputEncoding=$utf8
$local=Join-Path $root '.sentinel'
$log=Join-Path $root 'storage\logs\sentinel-bootstrap.log'
$script:stage='Detectando ambiente'
$secrets=New-Object 'Collections.Generic.List[string]'
$tmp=$null; $lockHandle=$null; $exitCode=1; $state=@{}
$avisos=New-Object 'Collections.Generic.List[string]'
$script:etapa=0; $inicio=Get-Date
# Senha das contas da clinica na DEMO DA BANCA (decisao do Lucas, 30/11): so vale se o .env e a variavel DEMO_SENHA estiverem vazios.
# Producao real nunca usa senha fixa em arquivo versionado.
$senhaDemoPadrao='Sentinel@2026'
function Write-Utf8($path,$value) { [IO.File]::WriteAllText($path,$value,$utf8) }
function Protect-Directory($path) {
    $acl=New-Object Security.AccessControl.DirectorySecurity
    $acl.SetAccessRuleProtection($true,$false)
    foreach ($sid in @([Security.Principal.WindowsIdentity]::GetCurrent().User,(New-Object Security.Principal.SecurityIdentifier('S-1-5-18')))) {
        $acl.AddAccessRule((New-Object Security.AccessControl.FileSystemAccessRule($sid,'FullControl','ContainerInherit,ObjectInherit','None','Allow')))
    }
    Set-Acl -LiteralPath $path -AclObject $acl
}
function Redact([string]$text) {
    foreach ($secret in $secrets) { if ($secret) { $text=$text.Replace($secret,'[REDACTED]') } }
    $text=$text -replace '(?i)((?:password|api[_-]?key|app_key|token|secret)\s*[=:]\s*)[^\r\n]+','$1[REDACTED]'
    return ($text -replace '(?i)(://)[^\s/@]+:[^\s/@]+@','$1[REDACTED]@')
}
function Log([string]$text) { [IO.File]::AppendAllText($log,('{0:s} [{1}] {2}' -f (Get-Date),$stage,(Redact $text))+"`r`n",$utf8) }
function Step($name) { $script:stage=$name; $script:etapa++; $total=[Math]::Max(14,$script:etapa); Write-Host "`n[$($script:etapa)/$total] $name" -ForegroundColor Cyan; Log 'Inicio' }
function Ok($text) { Write-Host "[OK] $text" -ForegroundColor Green; Log $text }
function Aviso($text) { Write-Host "[AVISO] $text" -ForegroundColor Yellow; Log $text; $avisos.Add($text) }
function Run($exe,[string[]]$arguments,[switch]$AllowFailure) {
    if ([IO.Path]::GetFileName($exe) -eq 'winget.exe') {
        # Some machines have a stalled App Installer/source. Bound our own child only.
        $stdout=Join-Path $tmp 'winget-out.txt'; $stderr=Join-Path $tmp 'winget-err.txt'
        $child=Start-Process $exe -ArgumentList $arguments -WindowStyle Hidden -RedirectStandardOutput $stdout -RedirectStandardError $stderr -PassThru
        $limit=600000; if ($arguments[0] -eq 'show') { $limit=45000 }
        if (!$child.WaitForExit($limit)) { $child.Kill(); $child.WaitForExit(); Log 'winget excedeu o prazo; usando alternativa oficial.'; return @{Code=1;Text='winget timeout'} }
        $child.WaitForExit(); $text=[IO.File]::ReadAllText($stdout)+[IO.File]::ReadAllText($stderr); Log $text
        return @{Code=$child.ExitCode;Text=$text}
    }
    $old=$ErrorActionPreference; $ErrorActionPreference='Continue'
    try { $out=@(& $exe @arguments 2>&1); $code=$LASTEXITCODE } finally { $ErrorActionPreference=$old }
    $text=($out | ForEach-Object { $_.ToString() }) -join "`n"
    Log $text
    if ($code -ne 0 -and !$AllowFailure) {
        Write-Host (Redact $text) -ForegroundColor Red
        throw "Comando falhou (codigo $code): $([IO.Path]::GetFileName($exe)) $($arguments -join ' '). Consulte o log."
    }
    return @{Code=$code; Text=$text}
}
function Secret-Input($label) {
    if ($env:SENTINEL_NONINTERACTIVE) { throw "$label ausente. Execute instalar.bat interativamente para informar a credencial." }
    $value=[Net.NetworkCredential]::new('',(Read-Host $label -AsSecureString)).Password
    if ($value) { $secrets.Add($value) }; return $value
}
function New-Password {
    $bytes=New-Object byte[] 32; $rng=[Security.Cryptography.RandomNumberGenerator]::Create()
    try { $rng.GetBytes($bytes) } finally { $rng.Dispose() }
    $value=[Convert]::ToBase64String($bytes).TrimEnd('='); $secrets.Add($value); return $value
}
function Barra([int]$pct,[string]$texto) {
    # Reescreve a mesma linha do console ("`r"), sem Write-Progress.
    $pct=[Math]::Max(0,[Math]::Min(100,$pct)); $cheio=[int][Math]::Floor($pct/4)
    Write-Host ("`r  ["+('#'*$cheio).PadRight(25,'.')+"] "+"$pct% $texto".PadRight(40)) -NoNewline
}
function Save-ComBarra($url,$destination) {
    # Prazos curtos: em rede que derruba a conexao, o padrao do .NET deixava a tela parada por varios minutos.
    Write-Host "  Conectando em $(([uri]$url).Host)..."
    $pedido=[Net.WebRequest]::Create($url); $pedido.Timeout=30000; $pedido.ReadWriteTimeout=60000
    $resposta=$pedido.GetResponse(); $entrada=$null; $saida=$null
    try {
        $total=$resposta.ContentLength; $entrada=$resposta.GetResponseStream(); $saida=[IO.File]::Create($destination)
        $buffer=New-Object byte[] 1048576; $lido=[long]0; $relogio=[Diagnostics.Stopwatch]::StartNew()
        while (($n=$entrada.Read($buffer,0,$buffer.Length)) -gt 0) {
            $saida.Write($buffer,0,$n); $lido+=$n
            if ($relogio.ElapsedMilliseconds -ge 500) {
                $mb=[int]($lido/1MB)
                if ($total -gt 0) { Barra ([int](100*$lido/$total)) "($mb de $([int]($total/1MB)) MB)" } else { Write-Host "`r  $mb MB baixados" -NoNewline }
                $relogio.Restart()
            }
        }
        if ($total -gt 0 -and $lido -ne $total) { throw 'Download incompleto.' }
        Barra 100 'concluido'; Write-Host ''
    } finally { if ($saida) { $saida.Dispose() }; if ($entrada) { $entrada.Dispose() }; $resposta.Close() }
}
function Download($url,$destination,$hash='',$algorithm='SHA256',[switch]$ComBarra) {
    $uri=[uri]$url
    if ($uri.Scheme -ne 'https' -or $uri.Host -notmatch '(^|\.)(php\.net|getcomposer\.org|nodejs\.org|mysql\.com|microsoft\.com|aka\.ms|curl\.se|google\.com|adoptium\.net)$') { throw 'Origem de download nao autorizada.' }
    for ($attempt=1; $attempt -le 3; $attempt++) {
        try {
            if ($ComBarra) { Save-ComBarra $url $destination }
            else { Invoke-WebRequest -UseBasicParsing -Uri $url -OutFile $destination -TimeoutSec 300 }
            if ($hash-and (Get-FileHash -LiteralPath $destination -Algorithm $algorithm).Hash -ne $hash) { throw 'Checksum divergente.' }
            return
        } catch { if ($attempt -eq 3) { throw }; Log "Download falhou (tentativa $attempt de 3): $($_.Exception.Message)"; if ($ComBarra) { Write-Host "`n  Falhou (tentativa $attempt de 3); tentando de novo..." }; Start-Sleep -Seconds 2 }
    }
}
function Candidates($name,[string[]]$patterns) {
    $paths=@(Get-Command $name -All -ErrorAction SilentlyContinue | ForEach-Object Source)
    foreach ($pattern in $patterns) { $paths+=@(Get-Item -Path $pattern -ErrorAction SilentlyContinue | ForEach-Object FullName) }
    return @($paths | Where-Object { $_ -and (Test-Path -LiteralPath $_ -PathType Leaf) } | Select-Object -Unique)
}
function Save-State { Write-Utf8 (Join-Path $local 'state.json') ($state | ConvertTo-Json -Depth 5) }
function Fingerprint([string[]]$paths) {
    $items=foreach ($path in $paths) {
        if (Test-Path -LiteralPath $path) {
            Get-ChildItem -LiteralPath $path -File -Recurse | Sort-Object FullName | ForEach-Object { $_.FullName.Substring($root.Length)+':'+(Get-FileHash -LiteralPath $_.FullName -Algorithm SHA256).Hash }
        }
    }
    $sha=[Security.Cryptography.SHA256]::Create()
    try { return [BitConverter]::ToString($sha.ComputeHash($utf8.GetBytes(($items -join "`n")))) } finally { $sha.Dispose() }
}
function Bridge($action,$data=@{}) {
    # Credentials travel through stdin, never through command-line arguments/logs.
    $json=$data | ConvertTo-Json -Depth 10 -Compress
    $old=$ErrorActionPreference; $ErrorActionPreference='Continue'
    try { $output=$json | & $script:php $script:helper $action $root 2>&1; $code=$LASTEXITCODE } finally { $ErrorActionPreference=$old }
    if ($code -ne 0) { throw "Helper PHP ($action) falhou. Verifique sintaxe do .env, permissoes e dependencias." }
    $result=($output -join "`n") | ConvertFrom-Json
    return $result
}
function Load-Env {
    $script:cfg=@{}; $values=Bridge 'env-read'
    if ($values.ok -eq $false) { throw '.env invalido. Corrija sua sintaxe antes de continuar.' }
    foreach ($p in $values.PSObject.Properties) {
        $script:cfg[$p.Name]=[string]$p.Value
        if ($p.Name -match '(?i)KEY|PASSWORD|TOKEN|SECRET|URL' -and $p.Value) { $secrets.Add([string]$p.Value) }
    }
}
function Set-Env($values) {
    foreach ($key in $values.Keys) { if ($key -match '(?i)KEY|PASSWORD|TOKEN|SECRET' -and $values[$key]) { $secrets.Add([string]$values[$key]) } }
    if (!(Bridge 'env-set' $values).ok) { throw 'Nao foi possivel atualizar .env com seguranca.' }; Load-Env
}
function Db($action='probe',$overrides=@{}) {
    $data=@{host=$cfg.DB_HOST; port=$cfg.DB_PORT; database=$cfg.DB_DATABASE; user=$cfg.DB_USERNAME; password=$cfg.DB_PASSWORD}
    foreach ($key in $overrides.Keys) { $data[$key]=$overrides[$key] }; return Bridge $action $data
}
function Port-Open($hostname,[int]$port) {
    $client=New-Object Net.Sockets.TcpClient
    try { return ($client.ConnectAsync($hostname,$port).Wait(600) -and $client.Connected) } catch { return $false } finally { $client.Dispose() }
}
function Wait-MySql {
    $deadline=(Get-Date).AddSeconds(60)
    do { $result=Db; if ($result.ok -or $result.code -eq 1045) { return $result }; Start-Sleep -Milliseconds 750 } while ((Get-Date) -lt $deadline)
    return $result
}
function Ensure-VC {
    $vc=Get-ItemProperty 'HKLM:\SOFTWARE\Microsoft\VisualStudio\14.0\VC\Runtimes\x64' -ErrorAction SilentlyContinue
    if ($vc -and $vc.Installed -eq 1) { return }
    Write-Host 'Instalando runtime Microsoft Visual C++ (o Windows pode solicitar UAC)...'
    $file=Join-Path $tmp 'vc_redist.x64.exe'; Download 'https://aka.ms/vs/17/release/vc_redist.x64.exe' $file
    if ((Get-AuthenticodeSignature $file).Status -ne 'Valid') { throw 'Assinatura Microsoft invalida.' }
    $p=Start-Process $file -ArgumentList '/install /quiet /norestart' -Verb RunAs -WindowStyle Hidden -Wait -PassThru
    if ($p.ExitCode -notin 0,1638,3010) { throw 'Falha no runtime Visual C++. Verifique o UAC.' }
}
function Set-TempoMaximo([string]$content) {
    # N3: on Windows the limit is wall-clock; php.ini-development's 30 s ties with the AI timeout(30).
    # Ensures 60 s and never lowers: 0 (no limit) or >= 60 stay; a commented line counts as absent.
    $pattern='(?m)^[ \t]*max_execution_time[ \t]*=[ \t]*"?(\d+)"?[ \t]*(?=\r?$)'
    $active=[regex]::Matches($content,$pattern)
    if (!$active.Count) { return $content+"`r`nmax_execution_time = 60`r`n" }
    $current=[int]$active[$active.Count-1].Groups[1].Value
    if ($current -eq 0 -or $current -ge 60) { return $content }
    return [regex]::Replace($content,$pattern,'max_execution_time = 60')
}
function Set-IniValue([string]$content,[string]$key,[string]$value) {
    # Ativa (ou acrescenta) uma diretiva do php.ini; linha comentada conta como ausente.
    $pattern='(?m)^[ \t]*;?[ \t]*'+[regex]::Escape($key)+'[ \t]*=.*$'; $line=$key+' = "'+$value+'"'
    if ([regex]::IsMatch($content,$pattern)) { return [regex]::Replace($content,$pattern,{ param($m) $line },'IgnoreCase') }
    return $content+"`r`n"+$line+"`r`n"
}
function Ensure-Php {
    Step 'PHP e extensoes'
    # Linha 8.4 (a testada; composer.lock aceita 8.4.1 a 8.5). Piso de seguranca obrigatorio: 8.4.27. Se houver 8.4.x mais nova
    # no site oficial, ela e baixada para .sentinel (portatil) e usada: o PHP do Laragon/sistema nunca e alterado.
    $piso=[version]'8.4.27'; $alvo=$piso; $release=$null
    try {
        $releases=Invoke-RestMethod 'https://windows.php.net/downloads/releases/releases.json'
        $release=$releases.'8.4'
        if ($release -and [version]$release.version -gt $alvo) { $alvo=[version]$release.version }
    } catch { Aviso 'Nao foi possivel consultar a ultima versao do PHP (sem rede?). Exigindo ao menos 8.4.27.' }
    $available=@(); $aceitos=@()
    foreach ($candidate in (Candidates 'php.exe' @('C:\php\php.exe','C:\laragon\bin\php\*\php.exe',"$local\php-*\php.exe",'C:\Program Files\PHP\*\php.exe'))) {
        $probe=Run $candidate @('-n','-r','echo PHP_VERSION;') -AllowFailure
        if ($probe.Code -eq 0 -and $probe.Text.Trim() -match '^8\.4\.\d+$') {
            $item=@{Path=$candidate; Version=[version]$probe.Text.Trim()}
            if ($item.Version -ge $piso) { $aceitos+=$item }
            if ($item.Version -ge $alvo) { $available+=$item }
        }
    }
    if (!$available.Count) {
        if (!$release) { throw 'Nenhum PHP 8.4.27 ou mais novo encontrado e o site oficial (windows.php.net) esta inacessivel. Instale o PHP 8.4.27+ ou verifique a rede.' }
        Ensure-VC
        $zip=($release.PSObject.Properties | Where-Object Name -match '^nts-.*-x64$' | Select-Object -First 1).Value.zip
        if (!$zip.path -or !$zip.sha256) { throw 'Metadados oficiais PHP incompletos.' }
        $dest=Join-Path $local ('php-'+$release.version); $exe=Join-Path $dest 'php.exe'
        $usarExistente=$false
        for (;;) {
            try {
                if (!(Test-Path -LiteralPath $exe)) {
                    $archive=Join-Path $tmp 'php.zip'; Download ('https://windows.php.net/downloads/releases/'+$zip.path) $archive $zip.sha256
                    Expand-Archive -LiteralPath $archive -DestinationPath $dest -Force
                }
                $probe=Run $exe @('-n','-r','echo PHP_VERSION;') -AllowFailure
                if ($probe.Code -eq 0 -and $probe.Text.Trim() -eq $release.version) { break }
                throw 'O php.exe baixado nao executou.'
            } catch {
                Log ('PHP portatil: '+$_.Exception.Message)
                # O PHP mais novo nao veio, mas ja existe um que cumpre o piso 8.4.27: usa esse, com aviso (nunca fica preso).
                if ($aceitos.Count -and $env:SENTINEL_NONINTERACTIVE) { Aviso "PHP $($release.version) nao pode ser baixado/executado; usando o PHP existente (piso 8.4.27)."; $usarExistente=$true; break }
                if ($env:SENTINEL_NONINTERACTIVE) { throw "PHP $($release.version) bloqueado ou indisponivel (antivirus?). Libere $dest e execute de novo." }
                Write-Host "`n[PAUSA] O PHP $($release.version) (pasta $dest) foi bloqueado ou removido, provavelmente pelo ApexOne/antivirus." -ForegroundColor Yellow
                Write-Host '  No ApexOne: libere a pasta acima (Behavior Monitoring > Exception List) e aperte Enter para tentar de novo.'
                if ($aceitos.Count) { Write-Host '  Digite S e Enter para seguir com o PHP que ja existe (cumpre o piso 8.4.27).' } else { Write-Host '  Digite S e Enter para desistir.' }
                if ((Read-Host 'Enter = tentar de novo') -match '^\s*[sS]') {
                    if (!$aceitos.Count) { throw 'Instalacao interrompida: PHP bloqueado.' }
                    Aviso 'Seguindo com o PHP existente (piso 8.4.27), sem o mais novo.'; $usarExistente=$true; break
                }
                $resolved=[IO.Path]::GetFullPath($dest); $base=[IO.Path]::GetFullPath($local).TrimEnd('\')+'\'
                if ($resolved.StartsWith($base,[StringComparison]::OrdinalIgnoreCase) -and (Test-Path -LiteralPath $resolved)) { Remove-Item -LiteralPath $resolved -Recurse -Force -ErrorAction SilentlyContinue }
            }
        }
        if ($usarExistente) { $available=$aceitos } else { $available+=@{Path=$exe; Version=[version]$release.version} }
    }
    $script:php=($available | Sort-Object { $_.Version } -Descending | Select-Object -First 1).Path
    $phpDir=Split-Path $php; $env:Path="$phpDir;$env:Path"
    $ini=(Run $php @('-r','echo php_ini_loaded_file();')).Text.Trim()
    if (!$ini) { $ini=Join-Path $phpDir 'php.ini'; Copy-Item -LiteralPath (Join-Path $phpDir 'php.ini-development') -Destination $ini }
    $required=@('fileinfo','zip','openssl','mbstring','curl','pdo','pdo_mysql','mysqli','pdo_sqlite','sqlite3')   # pdo_sqlite/sqlite3: a suite de testes roda em SQLite em memoria (sem MySQL nem Laragon)
    $lock=Get-Content composer.lock -Raw | ConvertFrom-Json
    foreach ($package in @($lock.packages)+@($lock.'packages-dev')+@((Get-Content composer.json -Raw | ConvertFrom-Json))) {
        $required+=@($package.require.PSObject.Properties | Where-Object Name -like 'ext-*' | ForEach-Object { $_.Name.Substring(4) })
    }
    $modules=(Run $php @('-m')).Text -split '\r?\n'; $content=[IO.File]::ReadAllText($ini); $original=$content
    foreach ($ext in ($required | Select-Object -Unique)) {
        if ($modules -icontains $ext) { continue }
        $dll=Join-Path $phpDir "ext\php_$ext.dll"
        if (!(Test-Path -LiteralPath $dll)) { throw "Extensao $ext ausente em $phpDir. Instale um build oficial completo de PHP." }
        $pattern='(?m)^\s*;?\s*extension\s*=\s*"?(?:php_)?'+[regex]::Escape($ext)+'(?:\.dll)?"?\s*$'
        $content=[regex]::Replace($content,$pattern,'; configured by SENTINEL below')
        $content+="`r`nextension=`"$($dll.Replace('\','/'))`"`r`n"
    }
    $content=Set-TempoMaximo $content
    # PHP portatil (.sentinel): sem cacert.pem a chamada HTTPS a Anthropic falha por SSL. So o php.ini desta pasta e alterado.
    if ($phpDir.StartsWith($local,[StringComparison]::OrdinalIgnoreCase)) {
        $ca=Join-Path $local 'cacert.pem'
        if (!(Test-Path -LiteralPath $ca)) {
            try {
                $raw=(Invoke-WebRequest -UseBasicParsing -Uri 'https://curl.se/ca/cacert.pem.sha256' -TimeoutSec 60).Content
                if ($raw -is [byte[]]) { $raw=[Text.Encoding]::ASCII.GetString($raw) }
                $sha=(([string]$raw).Trim() -split '\s+')[0].ToUpper()
                Download 'https://curl.se/ca/cacert.pem' $ca $sha
            } catch { Remove-Item -LiteralPath $ca -Force -ErrorAction SilentlyContinue; Aviso "Nao foi possivel baixar o cacert.pem (sem rede?): $($_.Exception.Message). O agente de IA pode falhar por SSL ate rodar de novo com rede." }
        }
        if (Test-Path -LiteralPath $ca) { $caIni=$ca.Replace('\','/'); $content=Set-IniValue (Set-IniValue $content 'curl.cainfo' $caIni) 'openssl.cafile' $caIni }
    }
    if ($content -ne $original) {
        # Laragon compartilhado: copia o original uma unica vez e registra no log cada linha alterada.
        $backup="$ini.bak-sentinel"; if (!(Test-Path -LiteralPath $backup)) { Copy-Item -LiteralPath $ini -Destination $backup; Log "Copia do php.ini original: $backup" }
        Compare-Object @($original -split '\r?\n') @($content -split '\r?\n') -CaseSensitive | Where-Object { $_.InputObject } | ForEach-Object { Log ('php.ini {0} {1}' -f $(if ($_.SideIndicator -eq '=>') { '+' } else { '-' }),$_.InputObject) }
    }
    if ($content -ne $original) { Write-Utf8 $ini $content }
    $modules=(Run $php @('-m')).Text -split '\r?\n'
    foreach ($ext in ($required | Select-Object -Unique)) { if ($modules -inotcontains $ext) { throw "PHP nao carregou $ext. Confira $ini e suas DLLs." } }
    $null=Run $php @('--ini'); Ok ((Run $php @('-v')).Text.Split("`n")[0])
    # So confere e avisa: estes valores do php.ini nao sao alterados pelo instalador.
    $valores=((Run $php @('-r',"echo PHP_VERSION,'|',ini_get('session.upload_progress.enabled'),'|',ini_get('curl.cainfo'),'|',ini_get('openssl.cafile');")).Text.Trim().Split("`n")[-1]) -split '\|'
    if ([version]$valores[0] -lt [version]'8.4.27') { Aviso "PHP $($valores[0]) e anterior a 8.4.27 (correcoes de seguranca). No Laragon: menu PHP > Version > 8.4.27 ou mais nova; depois execute instalar.bat novamente." }
    if ($valores[1] -notin @('','0','off')) { Aviso "session.upload_progress.enabled esta ligado. Em $ini, defina session.upload_progress.enabled = 0 e execute instalar.bat novamente." }
    if (!$valores[2] -or !(Test-Path -LiteralPath $valores[2] -PathType Leaf)) { Aviso "curl.cainfo sem certificado: a chamada a API de IA falha (erro SSL). Em $ini, defina curl.cainfo apontando para um cacert.pem (no Laragon: C:\laragon\etc\ssl\cacert.pem)." }
    if (!$valores[3] -or !(Test-Path -LiteralPath $valores[3] -PathType Leaf)) { Aviso "openssl.cafile sem certificado: downloads HTTPS feitos pelo PHP podem falhar. Em $ini, defina openssl.cafile com o mesmo cacert.pem do curl.cainfo." }
}
function Ensure-Composer {
    Step 'Composer'; $script:composer=$null
    $paths=@('C:\ProgramData\ComposerSetup\bin\composer.phar','C:\laragon\bin\composer\composer.phar',"$local\composer.phar")
    foreach ($cmd in (Candidates 'composer.bat' @())) { $paths+=(Join-Path (Split-Path $cmd) 'composer.phar') }
    foreach ($candidate in (Candidates 'composer.phar' $paths)) {
        if ((Run $php @($candidate,'--version','--no-ansi') -AllowFailure).Code -eq 0) { $script:composer=$candidate; break }
    }
    if (!$composer) {
        $setup=Join-Path $tmp 'composer-setup.php'; $sig=(Invoke-RestMethod 'https://composer.github.io/installer.sig').Trim()
        Download 'https://getcomposer.org/installer' $setup $sig 'SHA384'
        $null=Run $php @($setup,'--2',"--install-dir=$local",'--filename=composer.phar','--quiet'); $script:composer=Join-Path $local 'composer.phar'
    }
    Ok ((Run $php @($composer,'--version','--no-ansi')).Text.Split("`n")[0])
    $null=Run $php @($composer,'check-platform-reqs','--lock','--no-ansi')
}
function Ensure-Node {
    if (!(Test-Path package.json)) { return }; Step 'Node e NPM'
    $checker=Join-Path $tmp 'node-check.cjs'
    Write-Utf8 $checker @'
const fs=require('fs'),path=require('path');
try {
 const dir=process.argv[2],root=process.argv[3],v=process.version;
 const semver=require(path.join(dir,'node_modules/npm/node_modules/semver'));
 const pkg=JSON.parse(fs.readFileSync(path.join(root,'package.json')));
 const file=path.join(root,'package-lock.json');
 const packages=fs.existsSync(file)?JSON.parse(fs.readFileSync(file)).packages||{}:{};
 const ranges=[pkg.engines?.node,...Object.values(packages).map(p=>p.engines?.node)].filter(Boolean);
 if(!ranges.every(r=>semver.satisfies(v,r)))process.exit(1);
 const npm=JSON.parse(fs.readFileSync(path.join(dir,'node_modules/npm/package.json')));
 if(pkg.engines?.npm&&!semver.satisfies(npm.version,pkg.engines.npm))process.exit(1);
 console.log(v);
}catch(e){process.exit(2);}
'@
    $script:node=$null
    foreach ($candidate in (Candidates 'node.exe' @('C:\Program Files\nodejs\node.exe','C:\laragon\bin\nodejs\*\node.exe',"$local\node-*\node.exe"))) {
        $dir=Split-Path $candidate
        if ((Test-Path -LiteralPath (Join-Path $dir 'npm.cmd')) -and (Run $candidate @($checker,$dir,$root) -AllowFailure).Code -eq 0) { $script:node=$candidate; break }
    }
    if (!$node) {
        $releases=Invoke-RestMethod 'https://nodejs.org/dist/index.json'
        $tried=@{}
        foreach ($release in ($releases | Where-Object { $_.lts })) {
            $major=($release.version -split '\.')[0]; if ($tried[$major]) { continue }; $tried[$major]=$true
            if ([int]$major.TrimStart('v') -lt 22) { continue }
            $name="node-$($release.version)-win-x64"; $base="https://nodejs.org/dist/$($release.version)"
            $sums=Invoke-RestMethod "$base/SHASUMS256.txt"
            $match=[regex]::Match($sums,'(?m)^([a-f0-9]{64})\s+'+[regex]::Escape("$name.zip")+'\s*$')
            if (!$match.Success) { throw 'Checksum Node nao encontrado.' }
            $archive=Join-Path $tmp 'node.zip'; Download "$base/$name.zip" $archive $match.Groups[1].Value
            Expand-Archive -LiteralPath $archive -DestinationPath $local -Force
            $dir=Join-Path $local $name; $candidate=Join-Path $dir 'node.exe'
            if ((Run $candidate @($checker,$dir,$root) -AllowFailure).Code -eq 0) { $script:node=$candidate; break }
        }
    }
    if (!$node) { throw 'Nenhum Node LTS compativel com engines encontrado.' }
    $dir=Split-Path $node; $env:Path="$dir;$env:Path"; $script:npm=Join-Path $dir 'npm.cmd'
    Ok ('Node '+(Run $node @('--version')).Text.Trim()); Ok ('NPM '+(Run $npm @('--version')).Text.Trim())
}
function Start-ManagedMySql {
    $managed=Join-Path $local 'mysql'; $metadata=Join-Path $managed 'server.json'
    if (Test-Path -LiteralPath $metadata) { $server=Get-Content -LiteralPath $metadata -Raw | ConvertFrom-Json }
    else {
        New-Item -ItemType Directory -Force -Path $managed | Out-Null; Protect-Directory $managed
        $binaries=@(Candidates 'mysqld.exe' @('C:\Program Files\MySQL\MySQL Server 8.4\bin\mysqld.exe',"$local\mysql-*\bin\mysqld.exe"))
        if (!$binaries.Count) {
            # ID verified in the Microsoft winget repository; validate availability at runtime.
            $winget=Get-Command winget.exe -ErrorAction SilentlyContinue
            if ($winget) {
                $shown=Run $winget.Source @('show','--id','Oracle.MySQL','--exact','--source','winget','--accept-source-agreements','--disable-interactivity') -AllowFailure
                if ($shown.Code -eq 0) {
                    $null=Run $winget.Source @('install','--id','Oracle.MySQL','--exact','--source','winget','--silent','--accept-package-agreements','--accept-source-agreements','--disable-interactivity') -AllowFailure
                    $binaries=@(Candidates 'mysqld.exe' @('C:\Program Files\MySQL\MySQL Server *\bin\mysqld.exe'))
                }
            }
        }
        if (!$binaries.Count) {
            # Portable fallback: Microsoft release metadata, Oracle binary, no fixed patch URL.
            $versions=Invoke-RestMethod 'https://api.github.com/repos/microsoft/winget-pkgs/contents/manifests/o/Oracle/MySQL'
            $version=$versions.name | Where-Object { $_ -match '^8\.4\.\d+$' } | Sort-Object { [version]$_ } -Descending | Select-Object -First 1
            if (!$version) { throw 'Nao foi possivel resolver MySQL 8.4 LTS.' }; Ensure-VC
            $archive=Join-Path $tmp 'mysql.zip'; Download "https://cdn.mysql.com/Downloads/MySQL-8.4/mysql-$version-winx64.zip" $archive
            Expand-Archive -LiteralPath $archive -DestinationPath $local -Force
            $binaries=@(Join-Path $local "mysql-$version-winx64\bin\mysqld.exe")
            if ((Get-AuthenticodeSignature $binaries[0]).Status -ne 'Valid') { throw 'Assinatura do mysqld oficial invalida.' }
        }
        $port=3306; while (Port-Open '127.0.0.1' $port) { $port++; if ($port -gt 3399) { throw 'Nenhuma porta MySQL disponivel.' } }
        $server=@{exe=$binaries[0]; port=$port}; Write-Utf8 $metadata ($server | ConvertTo-Json)
    }
    $adminFile=Join-Path $managed 'root.dpapi.xml'
    if (!(Test-Path -LiteralPath $adminFile)) { ConvertTo-SecureString (New-Password) -AsPlainText -Force | Export-Clixml -LiteralPath $adminFile }
    $admin=[Net.NetworkCredential]::new('',(Import-Clixml -LiteralPath $adminFile)).Password; $secrets.Add($admin)
    $data=Join-Path $managed 'data'; $ini=Join-Path $managed 'my.ini'
    Write-Utf8 $ini ("[mysqld]`r`nbasedir=`"$((Split-Path (Split-Path $server.exe)).Replace('\','/'))`"`r`ndatadir=`"$($data.Replace('\','/'))`"`r`nport=$($server.port)`r`nbind-address=127.0.0.1`r`nmysqlx=0`r`nlocal-infile=0`r`nlog-error=`"$((Join-Path $managed 'mysql.log').Replace('\','/'))`"`r`n")
    if (!(Test-Path -LiteralPath (Join-Path $data 'mysql'))) {
        if ((Test-Path -LiteralPath $data) -and @(Get-ChildItem -LiteralPath $data -Force).Count) { throw 'Inicializacao MySQL incompleta: preserve .sentinel/mysql/data e consulte mysql.log. Nenhum dado foi apagado.' }
        $null=Run $server.exe @("--defaults-file=$ini",'--initialize-insecure','--console')
    }
    Set-Env @{DB_HOST='127.0.0.1'; DB_PORT=[string]$server.port}
    if (!(Port-Open '127.0.0.1' $server.port)) {
        $init=Join-Path $tmp 'mysql-init.sql'
        # Protected temporary directory; base64 has no SQL quotes/backslashes.
        Write-Utf8 $init "ALTER USER 'root'@'localhost' IDENTIFIED BY '$admin';"
        $null=Start-Process $server.exe -ArgumentList @("--defaults-file=`"$ini`"","--init-file=`"$init`"") -WindowStyle Hidden -PassThru
        $deadline=(Get-Date).AddSeconds(60)
        do { $probe=Db 'probe' @{user='root'; password=$admin}; if ($probe.ok) { break }; Start-Sleep -Milliseconds 750 } while ((Get-Date) -lt $deadline)
        if (!$probe.ok) { throw 'MySQL local nao iniciou em 60 segundos. Consulte .sentinel/mysql/mysql.log.' }
        Remove-Item -LiteralPath $init -Force
    }
    if (!(Db).ok) {
        $password=$cfg.DB_PASSWORD
        if ($cfg.DB_USERNAME -ne 'sentinel_app' -or !$password) { $password=New-Password }
        # Persist before CREATE USER, so interruption cannot orphan a generated password.
        Set-Env @{DB_USERNAME='sentinel_app'; DB_PASSWORD=$password}
        $created=Db 'provision' @{user='root'; password=$admin; appPassword=$password}
        if (!$created.ok) { throw "Falha criando usuario dedicado (MySQL $($created.code))." }
        if (!(Db).ok) { throw 'Usuario dedicado existente tem outra senha. A senha do servidor nao foi alterada.' }
    }
}
function Ensure-MySql {
    Step 'MySQL'; $probe=Db
    if (!$probe.ok -and $cfg.DB_HOST -in @('127.0.0.1','localhost') -and !(Port-Open $cfg.DB_HOST ([int]$cfg.DB_PORT))) {
        # Reuse an already running local MySQL even when its configured port differs.
        $mysqlPids=@(Get-CimInstance Win32_Process -Filter "name='mysqld.exe'" | ForEach-Object ProcessId)
        if ($mysqlPids.Count) {
            foreach ($listener in @(Get-NetTCPConnection -State Listen -ErrorAction SilentlyContinue | Where-Object { $_.OwningProcess -in $mysqlPids })) {
                $test=Db 'probe' @{host='127.0.0.1';port=[string]$listener.LocalPort}
                if ($test.ok -and $test.version -notmatch 'MariaDB') { Set-Env @{DB_HOST='127.0.0.1';DB_PORT=[string]$listener.LocalPort}; $probe=$test; break }
            }
        }
    }
    if (!$probe.ok -and $cfg.DB_HOST -in @('127.0.0.1','localhost','::1') -and !(Port-Open $cfg.DB_HOST ([int]$cfg.DB_PORT))) {
        if (Test-Path -LiteralPath (Join-Path $local 'mysql\server.json')) { Start-ManagedMySql }
        else {
            $services=@(Get-CimInstance Win32_Service | Where-Object { $_.PathName -match 'mysqld\.exe' })
            foreach ($svc in $services) {
                if ($svc.State -eq 'Running') { continue }
                try { Start-Service -Name $svc.Name } catch {
                    $command="Start-Service -Name '$($svc.Name.Replace("'","''"))'"
                    $encoded=[Convert]::ToBase64String([Text.Encoding]::Unicode.GetBytes($command))
                    $p=Start-Process powershell.exe -Verb RunAs -WindowStyle Hidden -ArgumentList "-NoProfile -EncodedCommand $encoded" -Wait -PassThru
                    if ($p.ExitCode -ne 0) { throw 'Nao foi possivel iniciar o servico MySQL. Verifique o UAC.' }
                }; break
            }
            if ($services.Count) { $probe=Wait-MySql }
            else {
                $laragon=@(Candidates 'mysqld.exe' @('C:\laragon\bin\mysql\*\bin\mysqld.exe')); $started=$false
                foreach ($exe in $laragon) {
                    $ini=Join-Path (Split-Path (Split-Path $exe)) 'my.ini'
                    if (!(Test-Path -LiteralPath $ini)) { continue }
                    if ((Run $exe @('--version')).Text -match 'MariaDB') { continue }
                    $section=[regex]::Match([IO.File]::ReadAllText($ini),'(?ms)^\[mysqld\](.*?)(?=^\[|\z)').Groups[1].Value
                    $configuredPort=[regex]::Match($section,'(?m)^\s*port\s*=\s*(\d+)')
                    if ($configuredPort.Success) { Set-Env @{DB_PORT=$configuredPort.Groups[1].Value} }
                    if (Port-Open $cfg.DB_HOST ([int]$cfg.DB_PORT)) { $started=$true; $probe=Db; break }
                    $null=Start-Process $exe -ArgumentList "--defaults-file=`"$ini`"" -WindowStyle Hidden -PassThru
                    $started=$true; $probe=Wait-MySql; break
                }
                if (!$started) { Start-ManagedMySql }
            }
        }
    }
    $probe=Db
    if (!$probe.ok) {
        if ($probe.code -eq 1045) {
            $fallback=Db 'probe' @{user='root'; password=''}
            if ($fallback.ok -and $cfg.DB_HOST -in @('127.0.0.1','localhost')) { Set-Env @{DB_USERNAME='root'; DB_PASSWORD=''} }
            else {
                # Senha do MySQL desconhecida (ex.: outra maquina). Nunca se reseta nem se adivinha a senha do servidor.
                # 1) variaveis SENTINEL_DB_USER/SENTINEL_DB_PASSWORD; 2) ate 3 tentativas digitadas; 3) Enter = MySQL proprio isolado.
                $resolvido=$false; $local_=$cfg.DB_HOST -in @('127.0.0.1','localhost')
                if ($env:SENTINEL_DB_USER) {
                    if ($env:SENTINEL_DB_PASSWORD) { $secrets.Add($env:SENTINEL_DB_PASSWORD) }
                    $test=Db 'probe' @{user=$env:SENTINEL_DB_USER; password=[string]$env:SENTINEL_DB_PASSWORD}
                    if ($test.ok) { Set-Env @{DB_USERNAME=$env:SENTINEL_DB_USER; DB_PASSWORD=[string]$env:SENTINEL_DB_PASSWORD}; $resolvido=$true }
                    else { Aviso "SENTINEL_DB_USER/SENTINEL_DB_PASSWORD recusados pelo MySQL (codigo $($test.code))." }
                }
                if (!$resolvido -and $env:SENTINEL_NONINTERACTIVE) { throw 'MySQL recusou as credenciais. Defina SENTINEL_DB_USER e SENTINEL_DB_PASSWORD (usuario com acesso ao MySQL) ou execute interativamente.' }
                for ($attempt=1; !$resolvido -and $attempt -le 3; $attempt++) {
                    $prompt='Usuario do MySQL existente'; if ($local_) { $prompt+=' (Enter = criar um MySQL proprio do SENTINEL, isolado, sem tocar no existente)' }
                    $username=Read-Host $prompt
                    if (!$username) {
                        if (!$local_) { Write-Host 'MySQL remoto: informe um usuario.'; continue }
                        Write-Host 'Criando MySQL proprio do SENTINEL em porta livre...'; Start-ManagedMySql; $resolvido=$true; break
                    }
                    $password=Secret-Input 'Senha do MySQL existente'
                    $test=Db 'probe' @{user=$username; password=$password}
                    if ($test.ok) { Set-Env @{DB_USERNAME=$username; DB_PASSWORD=$password}; $resolvido=$true }
                    else { Write-Host "Credenciais recusadas (codigo $($test.code)), tentativa $attempt de 3." -ForegroundColor Yellow }
                }
                if (!$resolvido) { throw 'Credenciais MySQL recusadas 3 vezes. Rode de novo e, no usuario, aperte Enter para criar um MySQL proprio do SENTINEL.' }
            }
        } elseif ($cfg.DB_HOST -in @('127.0.0.1','localhost') -and (Port-Open $cfg.DB_HOST ([int]$cfg.DB_PORT)) -and $probe.code -in @(2002,2006,2013)) {
            Start-ManagedMySql
        } else { throw "MySQL indisponivel (codigo $($probe.code)). Confira host, porta e servico; nenhum processo foi encerrado." }
    }
    $probe=Db; if (!$probe.ok) { throw "Falha na conexao real MySQL (codigo $($probe.code))." }
    if ($probe.version -match 'MariaDB') { throw 'MariaDB detectado. Este instalador exige MySQL; nenhum servidor foi substituido.' }
    Ok ('MySQL '+$probe.version)
    $database=Db 'database'; if (!$database.ok) { throw "CREATE DATABASE/conexao recusada (codigo $($database.code)). Conceda acesso ao banco configurado." }
    Ok ('Banco '+$cfg.DB_DATABASE)
}
function Http-Ok($url,[int]$timeout=3) { try { $script:httpErro=''; $status=(Invoke-WebRequest -UseBasicParsing -Uri $url -TimeoutSec $timeout).StatusCode; if ($status -ne 200) { $script:httpErro="HTTP $status" }; return $status -eq 200 } catch { $script:httpErro=$_.Exception.Message; return $false } }
# O 1o GET depois do optimize:clear compila views e abre a sessao: pode passar de 3 s no servidor de uma thread so. Tenta por ate 60 s.
function Wait-Http($url) { $limite=(Get-Date).AddSeconds(60); while ($true) { if (Http-Ok $url 15) { return $true }; if ((Get-Date) -ge $limite) { return $false }; Start-Sleep -Seconds 1 } }
function Own-Server([int]$port) {
    foreach ($listener in @(Get-NetTCPConnection -State Listen -LocalPort $port -ErrorAction SilentlyContinue)) {
        $process=Get-CimInstance Win32_Process -Filter "ProcessId=$($listener.OwningProcess)" -ErrorAction SilentlyContinue
        if ($process.Name -eq 'php.exe' -and $process.CommandLine -match [regex]::Escape($root.TrimEnd('\')+'\') -and $process.CommandLine -match '(server\.php|artisan.+serve)') { return $true }
    }; return $false
}
function Git-Run([string[]]$arguments,[int]$timeoutMs=60000) {
    $out=Join-Path $tmp 'git-out.txt'; $err=Join-Path $tmp 'git-err.txt'
    $child=Start-Process $script:git -ArgumentList $arguments -WorkingDirectory $root -WindowStyle Hidden -RedirectStandardOutput $out -RedirectStandardError $err -PassThru
    if (!$child.WaitForExit($timeoutMs)) { try { $child.Kill() } catch {}; return @{Code=124;Text='git excedeu o prazo'} }
    $child.WaitForExit(); $text=([IO.File]::ReadAllText($out)+[IO.File]::ReadAllText($err)).Trim(); Log $text
    return @{Code=$child.ExitCode;Text=$text}
}
function Update-Codigo {
    # Melhor esforco, sem GitHub CLI: git fetch + merge --ff-only no upstream da branch atual. Nunca forca, nunca descarta,
    # nunca pede credencial. Qualquer problema vira aviso e o instalador segue com os arquivos que ja estao na pasta.
    Step 'Atualizar codigo (GitHub)'
    if ($env:SENTINEL_NO_PULL -eq '1') { Ok 'Atualizacao do codigo desligada (SENTINEL_NO_PULL=1)'; return $false }
    $found=Get-Command git.exe -ErrorAction SilentlyContinue
    if (!$found -or !(Test-Path -LiteralPath (Join-Path $root '.git'))) { Aviso 'Codigo nao atualizado: git nao instalado ou pasta sem repositorio. Seguindo com os arquivos atuais.'; return $false }
    $script:git=$found.Source; $oldPrompt=$env:GIT_TERMINAL_PROMPT; $oldGcm=$env:GCM_INTERACTIVE
    $env:GIT_TERMINAL_PROMPT='0'; $env:GCM_INTERACTIVE='never'
    try {
        $dirty=Git-Run @('status','--porcelain','--untracked-files=no')
        if ($dirty.Code -ne 0) { Aviso 'Codigo nao atualizado: git status falhou. Seguindo com os arquivos atuais.'; return $false }
        if ($dirty.Text) { Aviso 'Codigo nao atualizado: ha alteracoes locais nao salvas (commit ou stash antes). Seguindo com os arquivos atuais.'; return $false }
        $upstream=Git-Run @('rev-parse','--abbrev-ref','@{u}')
        if ($upstream.Code -ne 0) { Aviso 'Codigo nao atualizado: a branch atual nao tem upstream no GitHub. Seguindo com os arquivos atuais.'; return $false }
        if ((Git-Run @('fetch','--quiet')).Code -ne 0) { Aviso 'Codigo nao atualizado: nao foi possivel falar com o GitHub (rede ou login). Seguindo com os arquivos atuais.'; return $false }
        $behind=Git-Run @('rev-list','--count','HEAD..@{u}')
        if ($behind.Code -ne 0) { Aviso 'Codigo nao atualizado: nao foi possivel comparar com o GitHub.'; return $false }
        if ([int]$behind.Text -eq 0) { Ok ('Codigo ja esta igual ao GitHub ('+$upstream.Text+')'); return $false }
        $self=(Get-FileHash -LiteralPath $env:SENTINEL_BOOTSTRAP_FILE -Algorithm SHA256).Hash
        $merge=Git-Run @('merge','--ff-only','--quiet','@{u}')
        if ($merge.Code -ne 0) { Aviso 'Codigo nao atualizado: a branch local divergiu do GitHub (nada foi alterado). Resolva a mao e rode de novo.'; return $false }
        Ok ("Codigo atualizado: $($behind.Text) commit(s) novos de $($upstream.Text)")
        return ((Get-FileHash -LiteralPath $env:SENTINEL_BOOTSTRAP_FILE -Algorithm SHA256).Hash -ne $self)
    } finally { $env:GIT_TERMINAL_PROMPT=$oldPrompt; $env:GCM_INTERACTIVE=$oldGcm }
}

function Find-Avd([string]$avdHome,[string]$preferido) {
    # Celular virtual que ja existe e usa a imagem Android 35 com Google Play: o do instalador primeiro, depois qualquer outro.
    $nomes=@($preferido)+@(Get-ChildItem -Path (Join-Path $avdHome '*.ini') -ErrorAction SilentlyContinue | ForEach-Object BaseName)
    foreach ($nome in $nomes) {
        $config=Join-Path $avdHome "$nome.avd\config.ini"
        if ((Test-Path -LiteralPath (Join-Path $avdHome "$nome.ini")) -and (Test-Path -LiteralPath $config) -and
            [IO.File]::ReadAllText($config) -match '(?m)^image\.sysdir\.1\s*=\s*system-images[\\/]android-35[\\/]google_apis_playstore[\\/]x86_64') { return $nome }
    }
    return $null
}
function Find-Java([string]$proprio) {
    # So vale o Java 17+ que realmente executa (ha jbr quebrado do Android Studio que existe em disco e nao abre).
    $pastas=@($env:JAVA_HOME,$proprio)
    foreach ($padrao in @('Android\*\jbr','Java\*','Microsoft\jdk-*','Eclipse Adoptium\*')) { $pastas+=@(Get-Item -Path (Join-Path $env:ProgramFiles $padrao) -ErrorAction SilentlyContinue | ForEach-Object FullName) }
    foreach ($pasta in $pastas) {
        if (!$pasta -or !(Test-Path -LiteralPath (Join-Path $pasta 'bin\java.exe'))) { continue }
        try { $r=Run (Join-Path $pasta 'bin\java.exe') @('-version') -AllowFailure } catch { continue }
        if ($r.Code -eq 0 -and $r.Text -match 'version "(\d+)' -and [int]$Matches[1] -ge 17) { return $pasta }
    }
    return $null
}
function Install-Emulador {
    # Etapa opcional (01/12/2026): emulador Android para apresentar o Sentinel na tela de um celular. Tudo no perfil do usuario
    # (%LOCALAPPDATA%\Android, sem administrador). Qualquer falha aqui vira aviso: nunca derruba a instalacao do Sentinel.
    Step 'Emulador Android (opcional)'
    $androidDir=$env:SENTINEL_ANDROID_DIR; if (!$androidDir) { $androidDir=Join-Path $env:LOCALAPPDATA 'Android' }
    $jdk=Join-Path $androidDir 'jdk-17'; $avd='Sentinel_Pixel7'
    $avdHome=Join-Path $env:USERPROFILE '.android\avd'; $avdHomeCustom=$false
    if ($env:SENTINEL_ANDROID_DIR) { $avdHome=Join-Path $androidDir 'avd'; $avdHomeCustom=$true }
    # Antes de perguntar ou baixar: procura um Android SDK completo ja instalado (o do instalador ou o do Android Studio).
    $sdk=Join-Path $androidDir 'Sdk'; $temSdk=$false
    $candidatos=@($sdk)
    if (!$env:SENTINEL_ANDROID_DIR) { $candidatos+=@($env:ANDROID_SDK_ROOT,$env:ANDROID_HOME,'C:\Android\sdk') }
    foreach ($candidato in $candidatos) {
        if (!$candidato) { continue }
        $faltam=@('emulator\emulator.exe','platform-tools\adb.exe','system-images\android-35\google_apis_playstore\x86_64\system.img' | Where-Object { !(Test-Path -LiteralPath (Join-Path $candidato $_)) })
        if (!$faltam.Count) { $sdk=$candidato; $temSdk=$true; break }
    }
    $emu=Join-Path $sdk 'emulator\emulator.exe'; $adbExe=Join-Path $sdk 'platform-tools\adb.exe'
    $imagem=Join-Path $sdk 'system-images\android-35\google_apis_playstore\x86_64\system.img'
    $sm=Join-Path $sdk 'cmdline-tools\latest\bin\sdkmanager.bat'; $am=Join-Path $sdk 'cmdline-tools\latest\bin\avdmanager.bat'
    $existente=Find-Avd $avdHome $avd; if ($existente) { $avd=$existente }
    $pronto=$temSdk -and [bool]$existente
    if ($pronto) { Ok "Emulador Android ja instalado (SDK em $sdk, celular virtual $avd): nada a baixar" }
    elseif ($env:SENTINEL_EMULADOR -eq '1') { }
    elseif ($env:SENTINEL_NONINTERACTIVE) { Ok 'Emulador Android pulado (modo automatico). Para instalar: SENTINEL_EMULADOR=1'; return }
    elseif ($state.emulador -eq 'nao') { Ok 'Emulador Android pulado (voce recusou antes; apague .sentinel\state.json ou use SENTINEL_EMULADOR=1 para mudar)'; return }
    else {
        Write-Host '  Instalar tambem o emulador Android, para apresentar o Sentinel na tela de um celular?'
        Write-Host '  Baixa cerca de 3 GB (uns 20 minutos), instala em %LOCALAPPDATA%\Android sem administrador'
        Write-Host '  e aceita os termos de licenca do Android SDK em seu nome.'
        $resposta=Read-Host '  Instalar? (S/N) [S]'
        if ($resposta -and $resposta -notmatch '^\s*[sS]') { $state.emulador='nao'; Save-State; Ok 'Emulador Android pulado'; return }
        $state.emulador='sim'; Save-State
    }
    try {
        New-Item -ItemType Directory -Force -Path $androidDir,$sdk | Out-Null
        function Invoke-Sdk([string]$file,[string[]]$argumentos,[string]$entrada,[int]$minutos) {
            # Start-Process com entrada redirecionada: responde "y" as licencas sem depender de aspas do cmd.
            $saida=Join-Path $tmp ('sdk-'+[guid]::NewGuid().ToString('N')+'.txt')
            $filho=Start-Process -FilePath $file -ArgumentList $argumentos -RedirectStandardInput $entrada -RedirectStandardOutput $saida -RedirectStandardError ($saida+'.err') -WindowStyle Hidden -PassThru
            # Enquanto espera, mostra o ultimo percentual que o sdkmanager escreveu (reinicia a cada fase dele) e o tempo decorrido.
            $relogio=[Diagnostics.Stopwatch]::StartNew(); $mostrou=$false
            while (!$filho.WaitForExit(2000)) {
                if ($relogio.Elapsed.TotalMinutes -ge $minutos) { try { $filho.Kill() } catch {}; throw "Tempo esgotado em $(Split-Path $file -Leaf)." }
                $pct=0
                try {
                    $leitor=New-Object IO.StreamReader([IO.File]::Open($saida,'Open','Read','ReadWrite'))
                    try { $achados=[regex]::Matches($leitor.ReadToEnd(),'(\d{1,3})%') } finally { $leitor.Dispose() }
                    if ($achados.Count) { $pct=[int]$achados[$achados.Count-1].Groups[1].Value }
                } catch {}
                Barra $pct ('- '+$relogio.Elapsed.ToString('mm\:ss')); $mostrou=$true
            }
            if ($mostrou) { Write-Host '' }
            $filho.WaitForExit()
            $texto=[IO.File]::ReadAllText($saida)+[IO.File]::ReadAllText($saida+'.err')
            Log ($texto.Substring([Math]::Max(0,$texto.Length-1500)))
            return @{Code=$filho.ExitCode;Text=$texto}
        }
        $env:ANDROID_SDK_ROOT=$sdk; $env:ANDROID_HOME=$sdk
        if ($avdHomeCustom) { New-Item -ItemType Directory -Force -Path $avdHome | Out-Null; $env:ANDROID_AVD_HOME=$avdHome }
        # Java e ferramentas de linha de comando so servem para baixar o SDK ou criar o celular virtual.
        if (!$pronto) {
            $java=Find-Java $jdk
            if ($java) { Ok "Java ja instalado ($java)" }
            else {
                Write-Host '  Baixando o Java 17...'
                $zip=Join-Path $tmp 'jdk.zip'
                try { Download 'https://aka.ms/download-jdk/microsoft-jdk-17-windows-x64.zip' $zip -ComBarra }
                catch {
                    Write-Host '  A Microsoft nao respondeu; baixando o Java 17 da Adoptium...'
                    Download 'https://api.adoptium.net/v3/binary/latest/17/ga/windows/x64/jdk/hotspot/normal/eclipse' $zip -ComBarra
                }
                $dest=Join-Path $tmp 'jdk-x'; Expand-Archive -LiteralPath $zip -DestinationPath $dest -Force
                $pasta=Get-ChildItem -LiteralPath $dest -Directory | Select-Object -First 1
                if (Test-Path -LiteralPath $jdk) { Remove-Item -LiteralPath $jdk -Recurse -Force }
                Move-Item -LiteralPath $pasta.FullName -Destination $jdk
                if ((Get-AuthenticodeSignature (Join-Path $jdk 'bin\java.exe')).Status -ne 'Valid') { Remove-Item -LiteralPath $jdk -Recurse -Force; throw 'Assinatura do Java invalida.' }
                $java=$jdk
            }
            $env:JAVA_HOME=$java
        }
        if (!$pronto -and !(Test-Path -LiteralPath $sm)) {
            Write-Host '  Baixando as ferramentas do Android (Google)...'
            $zip=Join-Path $tmp 'cmdline.zip'
            Download 'https://dl.google.com/android/repository/commandlinetools-win-11076708_latest.zip' $zip '4D6931209EEBB1BFB7C7E8B240A6A3CB3AB24479EA294F3539429574B1EEC862' -ComBarra
            $dest=Join-Path $tmp 'cmdline-x'; Expand-Archive -LiteralPath $zip -DestinationPath $dest -Force
            New-Item -ItemType Directory -Force -Path (Join-Path $sdk 'cmdline-tools') | Out-Null
            if (Test-Path -LiteralPath (Join-Path $sdk 'cmdline-tools\latest')) { Remove-Item -LiteralPath (Join-Path $sdk 'cmdline-tools\latest') -Recurse -Force }
            Move-Item -LiteralPath (Join-Path $dest 'cmdline-tools') -Destination (Join-Path $sdk 'cmdline-tools\latest')
        }
        $sim=Join-Path $tmp 'yes.txt'; Write-Utf8 $sim ((1..80 | ForEach-Object { 'y' }) -join "`r`n")
        $nao=Join-Path $tmp 'no.txt'; Write-Utf8 $nao 'no'
        if (!$temSdk) {
            Write-Host '  Aceitando as licencas do Android SDK e baixando o emulador (cerca de 3 GB, aguarde)...'
            $null=Invoke-Sdk $sm @('--licenses') $sim 10
            $r=Invoke-Sdk $sm @('platform-tools','emulator','platforms;android-35','system-images;android-35;google_apis_playstore;x86_64') $sim 60
            if (!(Test-Path -LiteralPath $imagem)) { throw "O sdkmanager nao instalou a imagem do Android (codigo $($r.Code)). Consulte o log." }
        }
        if (!$existente) {
            Write-Host '  Criando o celular virtual (Pixel)...'
            $lista=(Invoke-Sdk $am @('list','device','-c') $nao 3).Text
            $aparelho='pixel'; foreach ($candidato in @('pixel_6','pixel_7')) { if ($lista -match "(?m)^$candidato\s*$") { $aparelho=$candidato } }
            $null=Invoke-Sdk $am @('create','avd','-n',$avd,'-k','system-images;android-35;google_apis_playstore;x86_64','-d',$aparelho,'--force') $nao 5
            if (!(Test-Path -LiteralPath (Join-Path $avdHome "$avd.ini"))) { throw 'O avdmanager nao criou o celular virtual. Consulte o log.' }
        }
        # O padrao do avdmanager (1,5 GB) deixa o Android lento no primeiro boot e o Chrome trava: 4 GB e 4 nucleos.
        $cfg=Join-Path $avdHome "$avd.avd\config.ini"
        if ($avd -eq 'Sentinel_Pixel7' -and (Test-Path -LiteralPath $cfg)) {   # celular virtual de outra origem nao e alterado
            $c=[IO.File]::ReadAllText($cfg)
            $c=[regex]::Replace($c,'(?m)^hw\.ramSize\s*=.*$','hw.ramSize = 4096M'); $c=[regex]::Replace($c,'(?m)^hw\.cpu\.ncore\s*=.*$','hw.cpu.ncore = 4')
            [IO.File]::WriteAllText($cfg,$c,$utf8)
        }
        $acel=(Run $emu @('-accel-check') -AllowFailure).Text
        if ($acel -notmatch 'is installed and usable') {
            Aviso 'O emulador nao tem aceleracao (WHPX): sem ela fica muito lento. Habilite "Plataforma de Hipervisor do Windows" (PowerShell como administrador: Enable-WindowsOptionalFeature -Online -FeatureName HypervisorPlatform) e reinicie o PC.'
        }
        $linhaAvd=''; if ($avdHomeCustom) { $linhaAvd='set "ANDROID_AVD_HOME='+$avdHome+'"' }
        $modelo=@'
@echo off
setlocal
REM Abre o Sentinel (rodando neste PC em 127.0.0.1:8000) dentro do emulador Android, para apresentar na tela do celular.
REM Pre-requisito: o Sentinel precisa estar no ar (rode o instalar.bat do projeto antes).
set "SDK=@@SDK@@"
set "ANDROID_SDK_ROOT=%SDK%"
set "ANDROID_HOME=%SDK%"
@@AVDHOMELINE@@
set "ADB=%SDK%\platform-tools\adb.exe"
set "EMU=%SDK%\emulator\emulator.exe"
set "AVD=@@AVD@@"
set "URL=http://localhost:@@PORT@@"

echo.
echo  SENTINEL no emulador Android
echo  ----------------------------

powershell.exe -NoProfile -Command "try { (Invoke-WebRequest -UseBasicParsing -Uri 'http://127.0.0.1:@@PORT@@/up' -TimeoutSec 5).StatusCode | Out-Null; exit 0 } catch { exit 1 }"
if errorlevel 1 (
    echo  [ERRO] O Sentinel nao esta respondendo em http://127.0.0.1:@@PORT@@
    echo         Rode o instalar.bat do projeto primeiro e tente de novo.
    pause
    exit /b 1
)
echo  [OK] Sentinel no ar neste PC.

"%ADB%" start-server >nul 2>&1
"%ADB%" devices | findstr /R /C:"emulator-.*device$" >nul
if errorlevel 1 (
    echo  Ligando o emulador %AVD% ^(a primeira vez demora alguns minutos^)...
    start "" "%EMU%" -avd %AVD% -gpu host -no-boot-anim -no-audio
)

echo  Esperando o Android iniciar...
"%ADB%" wait-for-device
:esperar
for /f "delims=" %%b in ('"%ADB%" shell getprop sys.boot_completed 2^>nul') do set "BOOT=%%b"
if not "%BOOT%"=="1" (
    "%SystemRoot%System32	imeout.exe" /t 3 /nobreak >nul
    goto esperar
)
echo  [OK] Android pronto.

"%ADB%" reverse tcp:@@PORT@@ tcp:@@PORT@@ >nul
echo  [OK] Ponte ligada: localhost:@@PORT@@ do celular = Sentinel deste PC.

REM Depois do boot, o Google Play ainda se atualiza por alguns minutos e deixa o Android lento: espera a carga baixar.
echo  Esperando o Android assentar ^(ate 2 minutos^)...
powershell.exe -NoProfile -Command "for ($i=0; $i -lt 12; $i++) { $l=[double](((& '%ADB%' shell cat /proc/loadavg) -split ' ')[0] -replace ',','.'); if ($l -lt 4) { break }; Start-Sleep 10 }"

"%ADB%" shell am start -a android.intent.action.VIEW -d %URL% -n com.android.chrome/com.google.android.apps.chrome.Main >nul 2>&1
echo  [OK] Abrindo %URL% no Chrome do emulador.
echo.
echo  Login: vet1@clinica.sentinel.br   Senha: Sentinel@2026
echo.
endlocal
'@
        $texto=$modelo.Replace('@@SDK@@',$sdk).Replace('@@AVD@@',$avd).Replace('@@AVDHOMELINE@@',$linhaAvd).Replace('@@PORT@@',[string]$port) -replace "`r?`n","`r`n"
        $launcher=Join-Path $androidDir 'abrir-sentinel-no-emulador.bat'
        Write-Utf8 $launcher $texto
        if ($env:SENTINEL_ANDROID_DIR) { $script:emuInfo=$launcher }   # pasta personalizada (avancado/teste): nao mexe no atalho da Area de Trabalho
        else {
            Copy-Item -LiteralPath $launcher -Destination (Join-Path ([Environment]::GetFolderPath('Desktop')) 'Abrir Sentinel no emulador.bat') -Force
            $script:emuInfo='Abrir Sentinel no emulador.bat (Area de Trabalho)'; $script:emuLauncher=$launcher
        }
        Ok "Emulador Android pronto ($avd, Android 35 com Google Play)"
    } catch {
        Aviso "Nao foi possivel preparar o emulador Android: $($_.Exception.Message) O Sentinel nao foi afetado; rode o instalar.bat de novo para tentar outra vez."
    }
}

try {
    Write-Host ''
    Write-Host '        .          ' -ForegroundColor Cyan
    Write-Host '       /^\         ' -ForegroundColor Cyan
    Write-Host '      |[o]|    S E N T I N E L' -ForegroundColor Cyan
    Write-Host '      |   |    Agente de IA com confirmacao humana' -ForegroundColor DarkCyan
    Write-Host '     /_____\   Instalador do ambiente local' -ForegroundColor DarkCyan
    Write-Host ''
    if (![Environment]::Is64BitOperatingSystem) { throw 'Os runtimes oficiais deste instalador exigem Windows de 64 bits.' }
    foreach ($dir in @($local,(Split-Path $log),'storage\framework\cache\data','storage\framework\sessions','storage\framework\views','bootstrap\cache')) { New-Item -ItemType Directory -Path $dir -Force | Out-Null }
    $lockHandle=[IO.File]::Open((Join-Path $local 'bootstrap.lock'),'OpenOrCreate','ReadWrite','None')
    $tmp=Join-Path ([IO.Path]::GetTempPath()) ('sentinel-bootstrap-'+[guid]::NewGuid().ToString('N'))
    New-Item -ItemType Directory -Path $tmp | Out-Null; Protect-Directory $tmp
    if (Test-Path -LiteralPath (Join-Path $local 'state.json')) {
        try { $saved=Get-Content -LiteralPath (Join-Path $local 'state.json') -Raw | ConvertFrom-Json; foreach ($p in $saved.PSObject.Properties) { $state[$p.Name]=$p.Value } } catch { Log 'Estado ilegivel; verificacoes completas serao repetidas.' }
    }
    if (Update-Codigo) { throw 'SENTINEL_REINICIAR' }
    if (!(Test-Path composer.lock)) { throw 'composer.lock ausente. Restaure o arquivo versionado.' }
    $envNovo=!(Test-Path .env)
    if (!(Test-Path .env)) { Copy-Item -LiteralPath .env.example -Destination .env }
    foreach ($line in [IO.File]::ReadAllLines((Join-Path $root '.env'))) {
        if ($line -match '^\s*[^#=]*(?:KEY|PASSWORD|TOKEN|SECRET)[^=]*=(.+)$') { $secrets.Add($Matches[1].Trim().Trim('"',"'")) }
    }
    Ensure-Php; Ensure-Composer
    Step 'Dependencias PHP'; $composerHash=Fingerprint @('composer.json','composer.lock')
    $installed=(Test-Path vendor/autoload.php) -and (Test-Path vendor/composer/installed.json)
    if ($installed) {
        $locked=Get-Content composer.lock -Raw | ConvertFrom-Json; $actual=Get-Content vendor/composer/installed.json -Raw | ConvertFrom-Json
        foreach ($pkg in @($locked.packages)+@($locked.'packages-dev')) {
            $found=@($actual.packages | Where-Object { $_.name -eq $pkg.name -and $_.version -eq $pkg.version })
            if (!$found.Count -or !(Test-Path -LiteralPath (Join-Path 'vendor' $pkg.name))) { $installed=$false; break }
        }
    }
    if (!$installed -or ($state.composer -and $state.composer -ne $composerHash)) { $null=Run $php @($composer,'install','--no-interaction','--prefer-dist','--no-ansi') }
    $null=Run $php @($composer,'check-platform-reqs','--no-ansi'); $state.composer=$composerHash; Save-State; Ok 'Dependencias PHP'
    $script:helper=Join-Path $tmp 'bridge.php'; $self=[IO.File]::ReadAllText($env:SENTINEL_BOOTSTRAP_FILE)
    Write-Utf8 $helper (($self -split '(?m)^# PHP_PAYLOAD\r?$',2)[1]); Load-Env
    Step '.env e API da Anthropic'
    if ($cfg.APP_ENV -and $cfg.APP_ENV -ne 'local') { throw 'Inicializador exclusivo do ambiente local. APP_ENV existente foi preservado.' }
    $defaults=@{APP_NAME='Sentinel'; APP_ENV='local'; APP_DEBUG='false'; APP_URL='http://127.0.0.1:8000'; DB_HOST='127.0.0.1'; DB_PORT='3306'; DB_DATABASE='sentinel'; DB_USERNAME='root'; SESSION_DRIVER='database'; SESSION_LIFETIME='120'; SESSION_ENCRYPT='true'; SESSION_PATH='/'; SESSION_DOMAIN='null'; BROADCAST_CONNECTION='log'; FILESYSTEM_DISK='local'; QUEUE_CONNECTION='database'; CACHE_STORE='database'; SENTINEL_IA_PROVEDOR='anthropic'; ANTHROPIC_MODEL='claude-haiku-5-5'}
    $updates=@{}; foreach ($key in $defaults.Keys) { if (!$cfg[$key]) { $updates[$key]=$defaults[$key] } }
    $updates.DB_CONNECTION='mysql'; if ($cfg.DB_URL) { $updates.DB_URL='' }; Set-Env $updates
    # .env recem-criado recebe os valores seguros (o .env.example traz APP_DEBUG=true); existente nunca e sobrescrito.
    $seguros=@{APP_DEBUG='false'; SESSION_ENCRYPT='true'}
    if ($envNovo) { Set-Env $seguros }
    else {
        foreach ($key in $seguros.Keys) {
            if ($cfg[$key] -eq $seguros[$key]) { continue }
            if ($key -eq 'APP_DEBUG') { Set-Env @{APP_DEBUG='false'}; Ok 'APP_DEBUG=false (erros detalhados desligados para a apresentacao)'; continue }
            if ($key -eq 'SESSION_ENCRYPT') { Set-Env @{SESSION_ENCRYPT='true'}; Ok 'SESSION_ENCRYPT=true (sessao criptografada)'; continue }
            Aviso "$key=$($cfg[$key]) no .env existente; para a apresentacao use $key=$($seguros[$key]). O instalador nao alterou o .env."
        }
    }
    if (!$cfg.ANTHROPIC_API_KEY -or $cfg.ANTHROPIC_API_KEY -match '^(your_|sua_|<|changeme)') {
        $key=$env:SENTINEL_ANTHROPIC_API_KEY; if (!$key) { $key=Secret-Input 'Anthropic API key (entrada oculta, salva somente no .env)' }
        if (!$key) { throw 'Anthropic API key nao informada.' }; Set-Env @{ANTHROPIC_API_KEY=$key}
    }
    # Inherited application variables must not redirect migrations to another database.
    foreach ($key in $cfg.Keys) { [Environment]::SetEnvironmentVariable($key,$null,'Process') }
    if (!$cfg.APP_KEY) { $null=Run $php @('artisan','config:clear','--no-ansi'); $null=Run $php @('artisan','key:generate','--force','--no-ansi'); Load-Env }
    if (!(Bridge 'key-check').ok) { throw 'APP_KEY existente invalida. Restaure a chave original; ela nao foi substituida.' }; Ok '.env e APP_KEY'
    Ensure-Node; Ensure-MySql
    # Choose APP_URL before hashing/building assets, so a port change is handled once.
    $port=8000
    if ($cfg.APP_URL -match '^http://127\.0\.0\.1:(8\d{3})/?$') { $port=[int]$Matches[1] }
    while (Port-Open '127.0.0.1' $port) { if (Own-Server $port) { break }; $port++; if ($port -gt 8999) { throw 'Nenhuma porta HTTP local disponivel.' } }
    $url="http://127.0.0.1:$port"
    if ($cfg.APP_URL -ne $url) { Set-Env @{APP_URL=$url} }
    Step 'Migrations'
    $null=Run $php @('artisan','config:clear','--no-ansi'); $null=Run $php @('artisan','migrate','--force','--no-interaction','--no-ansi')
    $null=Run $php @('artisan','migrate:status','--no-ansi')
    if (!(Bridge 'laravel-db').ok) { throw 'Laravel nao conseguiu consultar MySQL/tabelas de infraestrutura.' }; Ok 'Migrations e consulta real pelo Laravel'
    Step 'Dados da clinica (seed)'
    # Banco "plantado" = tem os marcadores do seed atual (contas, cadastros, empresas e movimento). Faltou algum: roda o db:seed,
    # que e idempotente (conta existente e preservada, cadastro so entra se ainda nao ha). Nada disso apaga dado.
    $status=Bridge 'seed-status'; if (!$status.ok) { throw 'Nao foi possivel conferir se o banco ja esta plantado (seed-status).' }
    $faltando=@($status.faltando)
    if (!$faltando.Count) { Ok 'Banco ja plantado (clinica veterinaria e petshop); nada a fazer' }
    else {
        Write-Host ('Faltam no banco: '+($faltando -join '; ')+'. Plantando (idempotente)...')
        # DEMO_SENHA (senha das contas da clinica): .env > variavel de ambiente > padrao da demo da banca. Gravada so no .env local.
        $demo=$cfg.DEMO_SENHA; if (!$demo) { $demo=$env:DEMO_SENHA }; if (!$demo) { $demo=$senhaDemoPadrao }
        $secrets.Add($demo)
        if ($demo.Trim().Length -lt 12 -or $demo.Trim().ToLower() -in @('sentinel123','password','12345678','123456789','admin123','senha123')) { throw 'DEMO_SENHA fraca (minimo 12 caracteres e fora da lista de senhas conhecidas). Corrija no .env.' }
        if ($cfg.DEMO_SENHA -ne $demo) { Set-Env @{DEMO_SENHA=$demo} }
        $seed=Bridge 'seed'; if (!$seed.ok) { throw 'Seed falhou e foi revertido em transacao. Verifique database/seeders.' }
        # So logins e a frase "senha = DEMO_SENHA" (o seeder nunca imprime a senha); vai ao console, nunca ao log.
        if ($seed.access) { Write-Host $seed.access }
        $depois=@((Bridge 'seed-status').faltando)
        if ($depois.Count) { throw ('Seed terminou mas ainda faltam: '+($depois -join '; ')+'. Consulte storage/logs/laravel.log.') }
        Ok 'Seed concluido (contas, cadastros, empresas e movimento da clinica)'
    }
    $access=Bridge 'access'; if (!$access.ok) { throw 'Nao foi possivel preparar o acesso local. Execute php artisan sentinel:preparar-acesso para revisar a conta existente.' }
    if ($access.access) { Write-Host $access.access }
    Step 'Front-end'
    if (Test-Path package.json) {
        $npmHash=Fingerprint @('package.json','package-lock.json'); $deps=Run $npm @('ls','--depth=0','--json') -AllowFailure
        if (!(Test-Path node_modules) -or $deps.Code -ne 0 -or ($state.npm -and $state.npm -ne $npmHash)) {
            if (!(Test-Path package-lock.json)) { throw 'package-lock.json ausente. Restaure o arquivo versionado.' }; $null=Run $npm @('ci','--no-audit','--no-fund')
        }
        $state.npm=Fingerprint @('package.json','package-lock.json'); Save-State
        $assets=Fingerprint @('resources','vite.config.js','package.json','package-lock.json','.env')
        $manifest=Join-Path $root 'public\build\manifest.json'; $buildOk=$false
        if (Test-Path -LiteralPath $manifest) {
            try { $entries=Get-Content -LiteralPath $manifest -Raw | ConvertFrom-Json; $buildOk=$true
                foreach ($p in $entries.PSObject.Properties) { if (!(Test-Path -LiteralPath (Join-Path 'public\build' $p.Value.file))) { $buildOk=$false } }
            } catch { $buildOk=$false }
        }
        if (!$buildOk -or $state.assets -ne $assets) { $null=Run $npm @('run','build') }
        if (!(Test-Path -LiteralPath $manifest)) { throw 'Build terminou sem public/build/manifest.json.' }
        if (Test-Path public/hot) { Remove-Item -LiteralPath (Join-Path $root 'public\hot') }
        $state.assets=$assets; Save-State; Ok 'Dependencias front-end e build'
        # Farol e meteoros (login/landing) sao Three.js gerado por codigo: dependem do pacote three e deste build.
        $built=Get-Content -LiteralPath $manifest -Raw | ConvertFrom-Json
        foreach ($entry in @('resources/js/login.js','resources/js/landing.js','resources/js/react/app.jsx')) {
            if (!$built.PSObject.Properties[$entry]) { throw "Build incompleto: $entry nao esta no manifest (farol/meteoros/telas)." }
        }
        if (!(Test-Path -LiteralPath (Join-Path $root 'node_modules\three\package.json'))) { throw 'Pacote three ausente (farol/meteoros). Rode o instalador de novo.' }
        if (!@(Get-ChildItem -LiteralPath (Join-Path $root 'public\build\assets') -Filter 'three-core*.js' -ErrorAction SilentlyContinue).Count) { throw 'Build sem o pacote three-core (farol/meteoros).' }
        if (!(Test-Path -LiteralPath (Join-Path $root 'public\build\fonts-manifest.json'))) { Aviso 'A fonte Instrument Sans nao foi baixada no build (sem internet?). O visual usa a fonte padrao ate rodar de novo com rede.' }
        Ok 'Farol, meteoros e telas React no build'
    }
    Step 'Validacao'
    $null=Run $php @('artisan','optimize:clear','--no-ansi'); $null=Run $php @('artisan','--version'); $null=Run $php @('artisan','about','--no-ansi')
    # Teste de TLS ate a Anthropic (sem chave: o esperado e HTTP 401/400; erro de certificado/rede aparece como erro curl).
    $tls=Join-Path $tmp 'tls.php'
    Write-Utf8 $tls "<?php `$c=curl_init('https://api.anthropic.com/v1/messages'); curl_setopt_array(`$c,[CURLOPT_RETURNTRANSFER=>1,CURLOPT_TIMEOUT=>20,CURLOPT_POST=>1,CURLOPT_POSTFIELDS=>'{}',CURLOPT_HTTPHEADER=>['content-type: application/json']]); curl_exec(`$c); echo curl_errno(`$c)===0?'OK '.curl_getinfo(`$c,CURLINFO_HTTP_CODE):'ERRO '.curl_errno(`$c).' '.curl_error(`$c);"
    $tlsResult=(Run $php @($tls) -AllowFailure).Text.Trim()
    if ($tlsResult -like 'OK *') { Ok 'HTTPS ate a API da Anthropic (certificados do PHP)' }
    else { Aviso "O PHP nao conseguiu abrir HTTPS para api.anthropic.com ($tlsResult). O agente de IA nao vai responder: confira rede, proxy e curl.cainfo no php.ini." }
    Install-Emulador
    Step 'Agendador (RF11)'
    # Sem administrador e sem pergunta: atalho na pasta Inicializar do usuario, que roda o arquivamento (idempotente) a cada entrada
    # no Windows. Se alguem ja criou a tarefa SENTINEL-arquivar-expirados no Agendador, ela vale e nada e criado.
    $tarefa='SENTINEL-arquivar-expirados'
    $atalho=Join-Path ([Environment]::GetFolderPath('Startup')) "$tarefa.lnk"
    if ((Run 'schtasks.exe' @('/Query','/TN',$tarefa) -AllowFailure).Code -eq 0) { Ok "Tarefa $tarefa ja existe no Agendador" }
    elseif (Test-Path -LiteralPath $atalho) { Ok 'Arquivamento da lixeira ja agendado (atalho em Inicializar)' }
    else {
        try {
            $link=(New-Object -ComObject WScript.Shell).CreateShortcut($atalho)
            $link.TargetPath=$php; $link.Arguments='"'+(Join-Path $root 'artisan')+'" sentinel:arquivar-expirados'; $link.WorkingDirectory=$root; $link.WindowStyle=7; $link.Description='SENTINEL: arquiva a lixeira expirada'; $link.Save()
            Ok 'Arquivamento da lixeira agendado a cada entrada no Windows (atalho em Inicializar, sem administrador)'
        } catch { Aviso "Nao foi possivel criar o atalho de Inicializar ($($_.Exception.Message)). Rode a mao: php artisan sentinel:arquivar-expirados" }
    }
    Step 'Iniciando SENTINEL'
    if (!(Own-Server $port)) {
        $launch=@{FilePath=$php; WorkingDirectory=$root; ArgumentList="`"$root\artisan`" serve --host=127.0.0.1 --port=$port --tries=1"; WindowStyle='Hidden'; PassThru=$true}
        if ($env:SENTINEL_NONINTERACTIVE) {
            $launch.WindowStyle='Hidden'
            $launch.RedirectStandardOutput=Join-Path $local 'server-output.log'
            $launch.RedirectStandardError=Join-Path $local 'server-error.log'
        }
        $serverProcess=Start-Process @launch
        Log ('Laravel PID '+$serverProcess.Id)
    }
    $deadline=(Get-Date).AddSeconds(30)
    while (!(Http-Ok "$url/up")) { if ((Get-Date) -ge $deadline) { throw 'HTTP /up nao retornou 200 em 30 segundos. Confira a janela Laravel e storage/logs/laravel.log.' }; Start-Sleep -Milliseconds 500 }
    foreach ($path in @('/','/login','/agente')) { if (!(Wait-Http ($url+$path))) { throw "HTTP $path falhou apos 60 s ($httpErro). Consulte storage/logs/laravel.log e a janela do servidor." }; Ok "GET $path" }
    # O JS do login (farol e meteoros) e o do app React precisam ser servidos de verdade, nao so existir em disco.
    $built=Get-Content -LiteralPath (Join-Path $root 'public\build\manifest.json') -Raw | ConvertFrom-Json
    foreach ($entry in @('resources/js/login.js','resources/js/react/app.jsx')) {
        $file=$built.PSObject.Properties[$entry].Value.file
        if (!(Wait-Http "$url/build/$file")) { throw "O servidor nao entregou /build/$file ($entry): $httpErro. Rode de novo ou consulte o log Laravel." }; Ok "GET /build/$file"
    }
    Ok 'Health check /up: HTTP 200'
    $exitCode=0
    $senhaMostrada=$cfg.DEMO_SENHA; if ($demo) { $senhaMostrada=$demo }
    $senhaTexto='a DEMO_SENHA do seu .env'; if ($senhaMostrada -eq $senhaDemoPadrao) { $senhaTexto=$senhaDemoPadrao }
    $iaOk=[bool]($cfg.ANTHROPIC_API_KEY -or $key)
    $iaTexto='chave da Anthropic configurada'; $iaCor='Green'
    if (!$iaOk) { $iaTexto='chave da Anthropic AUSENTE (o agente nao vai responder)'; $iaCor='Yellow' }
    if ($tlsResult -notlike 'OK *') { $iaTexto+=' | sem HTTPS ate a API'; $iaCor='Yellow' }
    $pidServidor=(Get-NetTCPConnection -State Listen -LocalPort $port -ErrorAction SilentlyContinue | Select-Object -First 1).OwningProcess
    $minutos=[int]((Get-Date)-$inicio).TotalSeconds
    Write-Host ''
    Write-Host '  =====================================================' -ForegroundColor Cyan
    Write-Host '   SENTINEL PRONTO' -ForegroundColor Green
    Write-Host '  =====================================================' -ForegroundColor Cyan
    Write-Host "   Endereco   $url"
    Write-Host '   Contas     vet1, vet2, vet3, recepcao1-3, estetica1-2, vendas1-2, administracao'
    Write-Host '              login: <conta>@clinica.sentinel.br'
    Write-Host "              senha: $senhaTexto"
    Write-Host "   IA         $iaTexto" -ForegroundColor $iaCor
    if ($script:emuInfo) { Write-Host "   Emulador   $($script:emuInfo)" }
    if ($pidServidor) {
        # O que escuta e o filho (php -S); o pai e o "artisan serve". Encerrar o pai com /T leva o filho junto.
        $serve=@(Get-CimInstance Win32_Process -Filter "Name='php.exe'" -ErrorAction SilentlyContinue | Where-Object { $_.CommandLine -match 'artisan.+serve' -and $_.CommandLine -like "*$root*" })
        $alvo=$pidServidor; if ($serve.Count) { $alvo=$serve[0].ProcessId }
        Write-Host "   Parar      taskkill /PID $alvo /T /F"
    }
    Write-Host "   Tempo      $minutos s"
    Write-Host '  =====================================================' -ForegroundColor Cyan
    if ($env:SENTINEL_NO_BROWSER -ne '1') { Write-Host '   Abrindo o navegador...'; Start-Process $url }
    if ($script:emuLauncher -and $env:SENTINEL_NO_BROWSER -ne '1') {
        Write-Host '   Abrindo o emulador com o Sentinel (a primeira vez leva alguns minutos; a janela do emulador abre sozinha)...'
        Start-Process -FilePath 'cmd.exe' -ArgumentList '/c',('"'+$script:emuLauncher+'"')
    }
    Log 'SENTINEL pronto'
    if ($avisos.Count) { Write-Host "`nAvisos ($($avisos.Count)):" -ForegroundColor Yellow; foreach ($aviso in $avisos) { Write-Host " - $aviso" -ForegroundColor Yellow } }
} catch {
    if ($_.Exception.Message -eq 'SENTINEL_REINICIAR') { $exitCode=10 }
    else {
        $message=Redact $_.Exception.Message
        Write-Host "`nERRO na etapa: $stage`nCausa: $message`nSugestao: consulte $log e execute instalar.bat novamente." -ForegroundColor Red
        if (Test-Path -LiteralPath (Split-Path $log)) { Log ($message+' (linha '+$_.InvocationInfo.ScriptLineNumber+')') }
    }
} finally {
    if ($lockHandle) { $lockHandle.Dispose() }
    if ($tmp) {
        $resolved=[IO.Path]::GetFullPath($tmp); $tempRoot=[IO.Path]::GetFullPath([IO.Path]::GetTempPath()).TrimEnd('\')+'\'
        if ($resolved.StartsWith($tempRoot,[StringComparison]::OrdinalIgnoreCase) -and [IO.Path]::GetFileName($resolved) -match '^sentinel-bootstrap-[a-f0-9]{32}$') { Remove-Item -LiteralPath $resolved -Recurse -Force -ErrorAction SilentlyContinue }
    }
}
exit $exitCode
<#
# PHP_PAYLOAD
<?php
// Only explicit safe results are emitted. No raw SQL/connection exception output.
$action=$argv[1]; $root=$argv[2]; chdir($root);
require $root.'/vendor/autoload.php';
$input=json_decode(preg_replace('/^\xEF\xBB\xBF/','',stream_get_contents(STDIN)),true,512,JSON_THROW_ON_ERROR);
function result(array $value): never { echo json_encode($value,JSON_THROW_ON_ERROR); exit(0); }
function appBoot(): void { global $root; $app=require $root.'/bootstrap/app.php'; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); }
try {
    if ($action==='env-read') { result(Dotenv\Dotenv::parse(file_get_contents('.env'))); }
    if ($action==='env-set') {
        $text=file_get_contents('.env'); $existing=Dotenv\Dotenv::parse($text);
        foreach ($input as $key=>$value) {
            if (!preg_match('/^[A-Z][A-Z0-9_]*$/',$key)) { throw new RuntimeException('Invalid key'); }
            $value=(string)$value;
            if (array_key_exists($key,$existing)&&$existing[$key]===$value) { continue; }
            if (!str_contains($value,"'")) { $encoded="'".$value."'"; }
            else { $encoded='"'.str_replace(['\\','"','$',"\n","\r"],['\\\\','\\"','\\$','\\n','\\r'],$value).'"'; }
            $line=$key.'='.$encoded; $pattern='/^\h*'.preg_quote($key,'/').'\h*=[^\r\n]*/m';
            if (preg_match($pattern,$text)) { $text=preg_replace_callback($pattern,fn()=>$line,$text); }
            else { $text=rtrim($text)."\r\n".$line."\r\n"; }
        }
        if (preg_match('/^host\s*=.*(?:supabase|postgres)/mi',$text)) { $text=preg_replace('/^(host|port|database|user)\s*=.*$/m','# legacy PostgreSQL: $0',$text); }
        Dotenv\Dotenv::parse($text);
        if ($text!==file_get_contents('.env')) {
            // Same-volume atomic replacement: an interrupted write cannot truncate .env.
            $temporary=tempnam(getcwd(),'.env.sentinel-');
            try {
                if (file_put_contents($temporary,$text,LOCK_EX)!==strlen($text)) { throw new RuntimeException('env write'); }
                $replaced=false;
                for ($attempt=0;$attempt<5;$attempt++) { if (@rename($temporary,'.env')) { $replaced=true; break; }; usleep(300000); }
                if (!$replaced) { throw new RuntimeException('env replace'); }
            } finally { if (is_file($temporary)) { unlink($temporary); } }
        }; result(['ok'=>true]);
    }
    if ($action==='key-check') {
        $env=Dotenv\Dotenv::parse(file_get_contents('.env')); $key=$env['APP_KEY']??'';
        $key=str_starts_with($key,'base64:')?base64_decode(substr($key,7),true):$key;
        result(['ok'=>is_string($key)&&Illuminate\Encryption\Encrypter::supported($key,$env['APP_CIPHER']??'AES-256-CBC')]);
    }
    if ($action==='laravel-db') {
        appBoot(); $db=Illuminate\Support\Facades\DB::connection(); if ($db->getDriverName()!=='mysql') { throw new RuntimeException('Not MySQL'); }
        $db->select('SELECT 1'); foreach (['sessions','cache','cache_locks','jobs','job_batches','failed_jobs'] as $table) { $db->table($table)->limit(1)->get(); }; result(['ok'=>true]);
    }
    if ($action==='seed-status') {
        // "Plantado" = marcadores do seed atual presentes (a clinica veterinaria + petshop e o unico tenant do projeto).
        appBoot(); $falta=[]; $db=Illuminate\Support\Facades\DB::class; $schema=Illuminate\Support\Facades\Schema::class;
        $tenant=Database\Seeders\ClinicaSeeder::TENANT;
        $contas=$schema::hasTable('users')?$db::table('users')->where('email','like','%@'.Database\Seeders\ClinicaSeeder::DOMINIO_EMAIL)->count():0;
        if ($contas<11) { $falta[]='contas da clinica ('.$contas.' de 11)'; }
        $temTutores=$schema::hasTable('tutores')&&$db::table('tutores')->where('tenant_id',$tenant)->exists();
        if (!$temTutores) { $falta[]='cadastros da clinica (tutores, pets, catalogo, agenda)'; }
        // Movimento ja plantado = a Larissa existe OU a agenda ja tem volume de movimento (o ClinicaSeeder sozinho deixa ~40
        // agendamentos, com o movimento sao centenas). Assim excluir a Larissa depois nao faz o movimento ser regravado por cima.
        $temLarissa=$schema::hasTable('tutores')&&$db::table('tutores')->where('tenant_id',$tenant)->where('nome','Larissa Campos')->exists();
        $agenda=$schema::hasTable('agendamentos')?$db::table('agendamentos')->where('tenant_id',$tenant)->count():0;
        if (!$temLarissa&&$agenda<300) { $falta[]='movimento da demonstracao (novembro e dezembro)'; }
        $empresas=$schema::hasTable('empresas_do_tenant')?$db::table('empresas_do_tenant')->where('tenant_id',$tenant)->count():0;
        if ($empresas<2) { $falta[]='empresas da clinica e do petshop'; }
        result(['ok'=>true,'faltando'=>$falta]);
    }
    if ($action==='seed') {
        // Os seeders da clinica sao idempotentes (conta existente preservada; cadastros e movimento so entram se ainda nao ha).
        appBoot(); $output=new Symfony\Component\Console\Output\BufferedOutput();
        Illuminate\Support\Facades\DB::transaction(function() use ($output) {
            $code=Illuminate\Support\Facades\Artisan::call('db:seed',['--force'=>true,'--no-interaction'=>true],$output);
            if ($code!==0) { throw new RuntimeException('Seeder failed'); }
        }); result(['ok'=>true,'access'=>$output->fetch()]);
    }
    if ($action==='access') {
        appBoot(); $output=new Symfony\Component\Console\Output\BufferedOutput();
        $code=Illuminate\Support\Facades\Artisan::call('sentinel:preparar-acesso',['--no-interaction'=>true],$output);
        result(['ok'=>$code===0,'access'=>$code===0?$output->fetch():null]);
    }
    if (!preg_match('/^[a-zA-Z0-9_.:-]+$/',$input['host'])||!ctype_digit((string)$input['port'])) { throw new RuntimeException('Invalid host/port'); }
    $pdo=new PDO('mysql:host='.$input['host'].';port='.$input['port'].';charset=utf8mb4',$input['user'],$input['password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_TIMEOUT=>3]);
    if ($action==='probe') { result(['ok'=>true,'version'=>$pdo->query('SELECT VERSION()')->fetchColumn()]); }
    if (!preg_match('/^[a-zA-Z0-9_]+$/',$input['database'])) { throw new RuntimeException('Invalid database name'); }; $name=$input['database'];
    if ($action==='database'||$action==='provision') {
        $exists=$pdo->prepare('SELECT SCHEMA_NAME FROM INFORMATION_SCHEMA.SCHEMATA WHERE SCHEMA_NAME=?'); $exists->execute([$name]);
        if (!$exists->fetchColumn()) { $pdo->exec("CREATE DATABASE IF NOT EXISTS `$name` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"); }
        $pdo->exec("USE `$name`");
        if ($action==='provision') {
            $password=$pdo->quote($input['appPassword']);
            $pdo->exec("CREATE USER IF NOT EXISTS 'sentinel_app'@'localhost' IDENTIFIED BY $password");
            $pdo->exec("GRANT ALL PRIVILEGES ON `$name`.* TO 'sentinel_app'@'localhost'");
        }; result(['ok'=>true,'empty'=>count($pdo->query('SHOW TABLES')->fetchAll())===0]);
    }; throw new RuntimeException('Unknown action');
} catch (Throwable $e) { result(['ok'=>false,'code'=>($e instanceof PDOException?($e->errorInfo[1]??(int)$e->getCode()):0),'type'=>(new ReflectionClass($e))->getShortName(),'message'=>$action==='seed'?$e->getMessage():null]); }
__halt_compiler();
#>
