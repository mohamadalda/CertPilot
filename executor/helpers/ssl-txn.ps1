<#
ssl-txn untuk Windows. Kontrak JSON sama dengan ssl-txn.py:
  version | detect | start <stage> | status <id> | commit <id> | rollback <id>
Perintah dan path berasal dari deteksi helper sendiri, transaksi berjalan lepas dari
sesi WinRM, dan perubahan dikembalikan bila tidak dikonfirmasi. Kompatibel PowerShell 5.1.
#>
param([Parameter(Position = 0)][string]$Command, [Parameter(Position = 1)][string]$Arg)
$ErrorActionPreference = 'Stop'
$ProgressPreference = 'SilentlyContinue'
$Version = '1.1.1'
$Root = if ($env:SSL_TXN_ROOT) { $env:SSL_TXN_ROOT } else { Join-Path $env:ProgramData 'SslUpdater' }
$OnWindows = ($PSVersionTable.PSVersion.Major -lt 6) -or $IsWindows
$Material = @{ fullchain = 'fullchain.pem'; cert = 'cert.pem'; chain = 'chain.pem'; key = 'key.pem'; bundle = 'bundle.pem' }
$Terminal = @('committed', 'rolled_back', 'rollback_failed', 'failed', 'dry_run_ok')
$Utf8 = New-Object System.Text.UTF8Encoding($false)

function Hide-Secret([string]$t) {
    if (-not $t) { return '' }
    $t = [regex]::Replace($t, '(?s)-----BEGIN [^-]*PRIVATE KEY-----.*?(-----END [^-]*PRIVATE KEY-----|\z)', '[KUNCI DISENSOR]')
    [regex]::Replace($t, '(?i)((?:pass(?:word|phrase|wd)?|secret|token|api[_-]?key|authorization)["'']?\s*[=:]\s*)("[^"]*"|''[^'']*''|\S+)', '$1[DISENSOR]')
}
function Get-Tail([string]$t, [int]$n = 25) { Hide-Secret ((("$t").Trim() -split "`r?`n" | Select-Object -Last $n) -join "`n") }
function Get-Epoch { [int64]([DateTime]::UtcNow - [DateTime]'1970-01-01').TotalSeconds }
function Read-Text([string]$p) { [IO.File]::ReadAllText($p) }
function Get-Sha([byte[]]$b) {
    $h = [Security.Cryptography.SHA256]::Create()
    try { ([BitConverter]::ToString($h.ComputeHash($b)) -replace '-', '').ToLower() } finally { $h.Dispose() }
}
function ConvertTo-Pem([byte[]]$der) {
    $b = [Convert]::ToBase64String($der) -replace '(.{64})', "`$1`n"
    "-----BEGIN CERTIFICATE-----`n" + $b.TrimEnd() + "`n-----END CERTIFICATE-----`n"
}
function Get-FirstCert([string]$t) {
    $m = [regex]::Match("$t", '(?s)-----BEGIN CERTIFICATE-----.+?-----END CERTIFICATE-----')
    if ($m.Success) { $m.Value } else { $null }
}
function Invoke-Native([string[]]$argv, [hashtable]$envs = @{}) {
    $old = $ErrorActionPreference; $ErrorActionPreference = 'Continue'
    foreach ($k in $envs.Keys) { [Environment]::SetEnvironmentVariable($k, $envs[$k]) }
    try {
        $rest = @($argv | Select-Object -Skip 1)
        $global:LASTEXITCODE = 0
        $out = & $argv[0] @rest 2>&1 | ForEach-Object { "$_" }
        @{ rc = $LASTEXITCODE; out = ($out -join "`n") }
    } catch { @{ rc = 127; out = "$_" } }
    finally {
        foreach ($k in $envs.Keys) { [Environment]::SetEnvironmentVariable($k, $null) }
        $ErrorActionPreference = $old
    }
}
function Get-Handshake([string]$h, [int]$port, [string]$sni, [int]$timeout = 4000) {
    $c = New-Object Net.Sockets.TcpClient
    try {
        if (-not $c.ConnectAsync($h, $port).Wait($timeout)) { throw "koneksi ke ${h}:$port melewati batas waktu" }
        $s = New-Object Net.Security.SslStream($c.GetStream(), $false, ([Net.Security.RemoteCertificateValidationCallback] { $true }))
        $s.ReadTimeout = $timeout; $s.WriteTimeout = $timeout
        $name = if ($sni) { $sni } else { $h }
        $s.AuthenticateAsClient($name, $null, [Security.Authentication.SslProtocols]::Tls12, $false)
        $der = $s.RemoteCertificate.GetRawCertData()
        $s.Dispose()
        @{ fp = (Get-Sha $der); pem = (ConvertTo-Pem $der) }
    } finally { $c.Close() }
}
function Write-InPlace([string]$path, [byte[]]$data) {
    $f = [IO.File]::Open($path, [IO.FileMode]::Truncate, [IO.FileAccess]::Write, [IO.FileShare]::Read)
    try { $f.Write($data, 0, $data.Length); $f.Flush($true) } finally { $f.Dispose() }
}

# ------------------------------------------------------------- model service
function New-Service($adapter, $name, $container) {
    $suffix = if ($container) { 'docker:' + $container.name } else { $name }
    @{ key = "${adapter}:$suffix"; adapter = $adapter; name = $name; container = $container; version = ''
       notes = @(); sites = @(); test = $null; reload = $null; testText = ''; reloadText = ''; logs = @(); wait = 30; service = $null }
}
function Get-HostPath($svc, [string]$p) {
    if (-not $svc.container) { return $p }
    if ($p -match '(^|[\\/])\.\.([\\/]|$)') { return $null }  # tidak boleh keluar dari volume
    $best = $null
    foreach ($m in $svc.container.mounts) {
        $d = $m.dst.TrimEnd('/', '\')
        if (($p -eq $d) -or $p.StartsWith($d + '/') -or $p.StartsWith($d + '\')) {
            if (-not $best -or $d.Length -gt $best.dst.Length) { $best = @{ dst = $d; src = $m.src } }
        }
    }
    if (-not $best) { return $null }
    $src = [regex]::Replace($best.src, '^/(?:run/desktop/mnt/host|host_mnt)/([a-z])/', '$1:/')
    $r = $src + $p.Substring($best.dst.Length)
    if ($OnWindows) { $r.Replace('/', '\') } else { $r }
}
function Read-SvcFile($svc, [string]$p) {
    if ($svc.container) { $r = Invoke-Native @('docker', 'exec', $svc.container.name, 'cat', $p); if ($r.rc -eq 0) { return $r.out }; return $null }
    if (Test-Path -LiteralPath $p -PathType Leaf) { Read-Text $p } else { $null }
}
function Add-Site($svc, $domains, $addr, [int]$port, $files, $secret, $reason, $pem) {
    $out = @()
    foreach ($f in $files) {
        $hp = if ($f.role -eq 'binding') { $f.path } else { Get-HostPath $svc $f.path }
        if (-not $hp) { $reason = "Sertifikat $($f.path) tertanam di image/container dan tidak berada di volume. Bangun ulang image atau pindahkan file ke volume." }
        elseif ($f.role -ne 'binding' -and -not (Test-Path -LiteralPath $hp -PathType Leaf)) { $reason = "File $hp tidak ditemukan" }
        if (-not $hp) { $hp = $f.path }
        $out += @{ path = $hp; role = $f.role; service_path = $f.path; realpath = $hp }
        if (-not $pem -and @('fullchain', 'cert', 'bundle') -contains $f.role) { $pem = Get-FirstCert (Read-SvcFile $svc $f.path) }
    }
    $lh = '127.0.0.1'; $lp = $port; $pub = $port
    if ($svc.container) {
        $pub = $svc.container.ports["$port"]
        if ($pub) { $lp = $pub } else { $lh = $svc.container.ip }
    } elseif ($addr -and @('*', '0.0.0.0', '::', '[::]', '_default_') -notcontains $addr) { $lh = $addr.Trim('[', ']') }
    $dom = @($domains | Where-Object { $_ -and $_ -ne '_' } | Sort-Object -Unique)
    if (-not $pem) { try { $sni = @($dom | Where-Object { $_ -notmatch '\*' })[0]; $pem = (Get-Handshake $lh $lp $sni 2000).pem } catch { } }
    $sig = "$port|" + ($dom -join ',') + '|' + (($out | ForEach-Object { $_.path }) -join ',')
    if (@($svc.sites | Where-Object { $_.sig -eq $sig }).Count) { return }
    $svc.sites += @{ sig = $sig; domains = $dom; port = $port; public_port = $pub; local_host = $lh; local_port = [int]$lp; files = $out
                     cert_pem = $pem; manual = [bool]$reason; reason = $reason; secret = $secret }
}
function Get-WinService([string]$pattern) {
    if (-not $OnWindows) { return @() }
    @(Get-CimInstance Win32_Service | Where-Object { $_.PathName -match $pattern })
}
function Get-Exe([string]$pathName) {
    if ($pathName -match '^"([^"]+)"') { $Matches[1] } else { ($pathName -split '\s')[0] }
}

# ------------------------------------------------------------- nginx
function Get-NginxTokens([string]$t) {
    $rx = [regex]'#[^\n]*|"((?:\\.|[^"\\])*)"|''((?:\\.|[^''\\])*)''|[{};]|(?:\$\{[^}]*\}|[^\s;{])+'
    foreach ($m in $rx.Matches($t)) {
        if ($m.Value[0] -eq '#') { continue }
        if ($m.Groups[1].Success) { @{ v = $m.Groups[1].Value; q = $true } }
        elseif ($m.Groups[2].Success) { @{ v = $m.Groups[2].Value; q = $true } }
        else { @{ v = $m.Value; q = $false } }
    }
}
function Get-NginxServers([string]$t) {
    $stack = New-Object Collections.ArrayList
    [void]$stack.Add(@{ name = ''; d = (New-Object Collections.ArrayList); parent = $null })
    $words = @()
    foreach ($k in Get-NginxTokens $t) {
        $top = $stack[$stack.Count - 1]
        if (-not $k.q -and $k.v -eq ';') { if ($words.Count) { [void]$top.d.Add([string[]]$words) }; $words = @() }
        elseif (-not $k.q -and $k.v -eq '{') {
            $n = if ($words.Count) { $words[0] } else { '' }
            [void]$stack.Add(@{ name = $n; d = (New-Object Collections.ArrayList); parent = $top }); $words = @()
        }
        elseif (-not $k.q -and $k.v -eq '}') {
            if ($stack.Count -gt 1) { $stack.RemoveAt($stack.Count - 1); if ($top.name -eq 'server' -and @('http', 'stream', '') -contains $top.parent.name) { $top } }
            $words = @()
        }
        else { $words += $k.v }
    }
}
function Get-Directive($blk, [string]$name) {
    $own = @($blk.d | Where-Object { $_[0] -eq $name })
    if (-not $own.Count -and $blk.parent) { $own = @($blk.parent.d | Where-Object { $_[0] -eq $name }) }
    foreach ($o in $own) { , @($o | Select-Object -Skip 1) }
}
function Add-NginxSites($svc, [string]$dump, [string]$base) {
    foreach ($b in @(Get-NginxServers $dump)) {
        $certs = @(Get-Directive $b 'ssl_certificate' | ForEach-Object { $_[0] })
        $keys = @(Get-Directive $b 'ssl_certificate_key' | ForEach-Object { $_[0] })
        if (-not $certs.Count) { continue }
        $names = @($b.d | Where-Object { $_[0] -eq 'server_name' } | ForEach-Object { $_ | Select-Object -Skip 1 } | Where-Object { $_ -notmatch '^~' })
        $reason = $null
        if (($certs + $keys) -match '\$') { $reason = 'Path sertifikat memakai variabel nginx, perlu ditangani manual' }
        elseif ($certs.Count -gt 1) { $reason = 'Beberapa sertifikat pada satu server block, perlu ditangani manual' }
        $files = @()
        for ($i = 0; $i -lt $certs.Count; $i++) {
            $abs = @($certs[$i], $keys[$i]) | ForEach-Object { if ($_ -match '^([A-Za-z]:|/|\\)') { $_ } else { "$base/$_" } }
            if ($abs[0] -eq $abs[1]) { $files += @{ path = $abs[0]; role = 'bundle' } }
            else { $files += @{ path = $abs[0]; role = 'fullchain' }, @{ path = $abs[1]; role = 'key' } }
        }
        foreach ($l in @($b.d | Where-Object { $_[0] -eq 'listen' -and $_ -contains 'ssl' })) {
            if ($l[1] -match '^(?:(\[[^\]]+\]|[^:]+):)?(\d+)$') {
                $a = $Matches[1]; $p = [int]$Matches[2]
                if ($a -match '^\[') { $a = '' }
                Add-Site $svc $names $a $p $files $null $reason $null
            }
        }
    }
}
function Find-Nginx {
    $svcs = Get-WinService 'nginx'
    $exes = @(Get-Process nginx -ErrorAction SilentlyContinue | ForEach-Object { $_.Path } | Sort-Object -Unique)
    if ($env:SSL_TXN_NGINX) { $exes = @($env:SSL_TXN_NGINX) }
    foreach ($exe in $exes) {
        $prefix = if ($env:SSL_TXN_NGINX_PREFIX) { $env:SSL_TXN_NGINX_PREFIX } else { Split-Path $exe }
        $s = New-Service 'nginx' $exe $null
        $call = @($exe, '-p', $prefix)
        $s.test = { Invoke-Native ($call + '-t') }.GetNewClosure()
        $s.testText = 'nginx -t'
        $ws = @($svcs | Where-Object { $_.PathName -like "*$prefix*" })
        if ($ws.Count -eq 1) {
            $s.service = $ws[0].Name; $n = $ws[0].Name
            $s.reload = { Restart-Service -Name $n -Force; @{ rc = 0; out = "service $n dimulai ulang" } }.GetNewClosure()
            $s.reloadText = "Restart-Service $n"
        } else {
            $s.reload = { Invoke-Native ($call + @('-s', 'reload')) }.GetNewClosure()
            $s.reloadText = 'nginx -s reload'
        }
        $s.logs = @("$prefix/logs/error.log")
        $r = & { Invoke-Native ($call + '-V') }
        if ($r.out -match 'nginx version: \S+?/(\S+)') { $s.version = $Matches[1] }
        Add-NginxSites $s (Invoke-Native ($call + '-T')).out "$prefix/conf"
        $s
    }
}

# ------------------------------------------------------------- apache
function Get-ServerName([string]$v) {
    # ServerName boleh memuat skema dan port, dan sering ditulis seperti URL
    (($v -replace '^https?://', '') -split '/')[0] -replace ':\d+$', ''
}
function Add-ApacheSites($svc, $texts, [string]$root) {
    $def = @{ SRVROOT = $root }
    foreach ($t in $texts) {
        $cur = $null
        foreach ($raw in ($t -replace '\\\r?\n', ' ') -split "`r?`n") {
            $line = $raw.Trim()
            if (-not $line -or $line[0] -eq '#') { continue }
            foreach ($k in @($def.Keys)) { $line = $line.Replace('${' + $k + '}', $def[$k]) }
            if ($line -match '(?i)^<VirtualHost\s+([^>]+)>') { $cur = @{ addr = $Matches[1] -split '\s+'; names = @(); d = @{} }; continue }
            if ($line -match '(?i)^</VirtualHost>') {
                if ($cur -and $cur.d['sslcertificatefile'] -and $cur.d['sslengine'] -match '(?i)^(on|optional)$') {
                    $abs = { param($p) if ($p -match '^([A-Za-z]:|/|\\)') { $p } else { "$root/$p" } }
                    $c = & $abs $cur.d['sslcertificatefile']; $chain = $cur.d['sslcertificatechainfile']
                    $k = if ($cur.d['sslcertificatekeyfile']) { & $abs $cur.d['sslcertificatekeyfile'] } else { $c }
                    if ($k -eq $c) { $files = @(@{ path = $c; role = 'bundle' }) }
                    else { $role = if ($chain) { 'cert' } else { 'fullchain' }; $files = @(@{ path = $c; role = $role }, @{ path = $k; role = 'key' }) }
                    if ($chain) { $files += @{ path = (& $abs $chain); role = 'chain' } }
                    foreach ($a in $cur.addr) {
                        $h = $a; $p = 443
                        if ($a -match '^(.*):(\d+)$') { $h = $Matches[1]; $p = [int]$Matches[2] }
                        Add-Site $svc $cur.names $h $p $files $null $null $null
                    }
                }
                $cur = $null; continue
            }
            $w = @([regex]::Matches($line, '"([^"]*)"|(\S+)') | ForEach-Object { if ($_.Groups[1].Success) { $_.Groups[1].Value } else { $_.Value } })
            if ($w.Count -lt 2) { continue }
            $d = $w[0].ToLower()
            if ($d -eq 'define' -and $w.Count -gt 2) { $def[$w[1]] = $w[2] }
            elseif ($d -eq 'serverroot') { $root = $w[1] }
            elseif ($cur -and @('servername', 'serveralias') -contains $d) { $cur.names += @($w | Select-Object -Skip 1 | ForEach-Object { Get-ServerName $_ }) }
            elseif ($cur -and $d -like 'ssl*') { $cur.d[$d] = $w[1] }
        }
    }
}
function Find-Apache {
    foreach ($ws in Get-WinService '(httpd|apache)\S*\.exe.*runservice') {
        $exe = Get-Exe $ws.PathName; $root = Split-Path (Split-Path $exe); $n = $ws.Name
        $s = New-Service 'apache' $n $null
        $s.service = $n; $s.testText = 'httpd -t'; $s.reloadText = "Restart-Service $n"
        $s.test = { Invoke-Native @($exe, '-t', '-n', $n) }.GetNewClosure()
        $s.reload = { Restart-Service -Name $n -Force; @{ rc = 0; out = "service $n dimulai ulang" } }.GetNewClosure()
        $s.logs = @("$root/logs/error.log")
        if ((Invoke-Native @($exe, '-v')).out -match 'Server version: \S+?/(\S+)') { $s.version = $Matches[1] }
        $inc = (Invoke-Native @($exe, '-t', '-n', $n, '-D', 'DUMP_INCLUDES')).out
        $paths = @([regex]::Matches($inc, '(?m)^\s*\(\S+\)\s+(.+?)\s*$') | ForEach-Object { $_.Groups[1].Value })
        if (-not $paths.Count) { $paths = @("$root/conf/httpd.conf") }
        Add-ApacheSites $s @($paths | Where-Object { Test-Path -LiteralPath $_ } | ForEach-Object { Read-Text $_ }) $root
        $s
    }
}

# ------------------------------------------------------------- tomcat
function Find-Tomcat {
    foreach ($ws in Get-WinService 'tomcat') {
        $n = $ws.Name; $base = $null; $jvm = $null
        foreach ($r in 'HKLM:\SOFTWARE\WOW6432Node', 'HKLM:\SOFTWARE') {
            $k = "$r\Apache Software Foundation\Procrun 2.0\$n\Parameters\Java"
            if (Test-Path $k) {
                $v = Get-ItemProperty $k
                $base = @($v.Options | Where-Object { $_ -match '^-Dcatalina\.base=' } | ForEach-Object { $_ -replace '^-Dcatalina\.base=', '' })[0]
                $jvm = $v.Jvm
            }
        }
        if (-not $base) { $base = Split-Path (Split-Path (Get-Exe $ws.PathName)) }
        $xmlPath = "$base\conf\server.xml"
        if (-not (Test-Path -LiteralPath $xmlPath)) { continue }
        $s = New-Service 'tomcat' $n $null
        $s.service = $n; $s.wait = 120; $s.logs = @("$base\logs\catalina*.log"); $s.testText = 'keytool -list'; $s.reloadText = "Restart-Service $n"
        $s.reload = { Restart-Service -Name $n -Force; @{ rc = 0; out = "service $n dimulai ulang" } }.GetNewClosure()
        $cand = @()
        if ($jvm -and $jvm -ne 'auto') { $cand += Join-Path (Split-Path (Split-Path (Split-Path $jvm))) 'bin\keytool.exe'; $cand += Join-Path (Split-Path (Split-Path $jvm)) 'keytool.exe' }
        foreach ($h in $env:JAVA_HOME, $env:JRE_HOME) { if ($h) { $cand += "$h\bin\keytool.exe" } }
        $c = Get-Command keytool -ErrorAction SilentlyContinue; if ($c) { $cand += $c.Source }
        $kt = @($cand | Where-Object { Test-Path $_ })[0]
        $stores = @()
        foreach ($con in ([xml](Read-Text $xmlPath)).SelectNodes("//Connector[translate(@SSLEnabled,'TRUE','true')='true']")) {
            $abs = { param($p) $p = $p -replace '^file:/+', ''; if ($p -match '^([A-Za-z]:|\\)') { $p } else { "$base\$p" } }
            $nodes = @($con.SelectNodes('SSLHostConfig/Certificate')); $legacy = -not $nodes.Count
            if ($legacy) { $nodes = @($con) }
            foreach ($c in $nodes) {
                $dom = @(); if (-not $legacy) { $dom = @($c.ParentNode.GetAttribute('hostName') | Where-Object { $_ -and $_ -ne '_default_' }) }
                $pre = if ($legacy) { @('keystoreFile', 'keystorePass', 'keyAlias', 'keystoreType') } else { @('certificateKeystoreFile', 'certificateKeystorePassword', 'certificateKeyAlias', 'certificateKeystoreType') }
                $reason = $null; $sec = $null
                if ($c.GetAttribute('certificateFile')) {
                    $ch = $c.GetAttribute('certificateChainFile'); $role = if ($ch) { 'cert' } else { 'fullchain' }
                    $files = @(@{ path = (& $abs $c.GetAttribute('certificateFile')); role = $role }, @{ path = (& $abs $c.GetAttribute('certificateKeyFile')); role = 'key' })
                    if ($ch) { $files += @{ path = (& $abs $ch); role = 'chain' } }
                } elseif ($c.GetAttribute($pre[0])) {
                    $pw = $c.GetAttribute($pre[1]); if (-not $pw) { $pw = 'changeit' }
                    $al = $c.GetAttribute($pre[2]); if (-not $al) { $al = 'tomcat' }
                    if ("$pw$($c.GetAttribute($pre[0]))" -match '\$\{') { $reason = 'Keystore memakai variabel ${...}, perlu ditangani manual' }
                    if (-not $kt) { $reason = 'keytool tidak ditemukan di server' }
                    $ty = $c.GetAttribute($pre[3]); if (-not $ty) { $ty = 'PKCS12' }
                    $p = & $abs $c.GetAttribute($pre[0])
                    $sec = @{ password = $pw; alias = $al; type = $ty.ToUpper(); keytool = $kt }; $stores += @{ path = $p; sec = $sec }
                    $files = @(@{ path = $p; role = 'keystore' })
                } else { continue }
                Add-Site $s $dom $con.GetAttribute('address') ([int]$con.GetAttribute('port')) $files $sec $reason $null
            }
        }
        $s.test = {
            [void][xml](Read-Text $xmlPath)
            foreach ($x in $stores) {
                $r = Invoke-Native @($x.sec.keytool, '-list', '-keystore', $x.path, '-storepass:env', 'KSPW') @{ KSPW = $x.sec.password }
                if ($r.rc) { return $r }
            }
            @{ rc = 0; out = 'server.xml dan keystore terbaca' }
        }.GetNewClosure()
        $s
    }
}

# ------------------------------------------------------------- IIS
function Get-IisBinding([string]$path) {
    # path: IIS:<site>|<ip:port:host>
    $x = $path.Substring(4) -split '\|', 2
    Get-WebBinding -Name $x[0] -Protocol https | Where-Object { $_.bindingInformation -eq $x[1] }
}
function Find-Iis {
    if (-not $OnWindows -or -not (Get-Module -ListAvailable WebAdministration)) { return }
    Import-Module WebAdministration
    $s = New-Service 'iis' 'host' $null
    $s.service = 'W3SVC'; $s.testText = 'Cek binding'; $s.reloadText = 'Binding berlaku langsung'
    $s.version = "$((Get-ItemProperty 'HKLM:\SOFTWARE\Microsoft\InetStp').VersionString)" -replace 'Version ', ''
    foreach ($site in Get-ChildItem IIS:\Sites) {
        foreach ($b in $site.bindings.Collection | Where-Object { $_.protocol -eq 'https' }) {
            if ($b.bindingInformation -notmatch '^(.*):(\d+):([^:]*)$') { continue }
            $ip = $Matches[1]; $port = [int]$Matches[2]; $h = $Matches[3]; $reason = $null; $pem = $null
            if ([int]$b.sslFlags -band 2) { $reason = 'Binding memakai Centralized Certificate Store, perlu ditangani manual' }
            $thumb = $b.certificateHash; if ($thumb -is [byte[]]) { $thumb = [BitConverter]::ToString($thumb) -replace '-', '' }
            $store = if ($b.certificateStoreName) { $b.certificateStoreName } else { 'My' }
            if ($thumb) { $c = Get-Item "Cert:\LocalMachine\$store\$thumb" -ErrorAction SilentlyContinue; if ($c) { $pem = ConvertTo-Pem $c.RawData } }
            Add-Site $s @($h) $ip $port @(@{ path = "IIS:$($site.Name)|$($b.bindingInformation)"; role = 'binding' }) $null $reason $pem
        }
    }
    $paths = @($s.sites | ForEach-Object { $_.files[0].path })
    $s.test = {
        foreach ($p in $paths) {
            $b = Get-IisBinding $p
            if (-not $b) { return @{ rc = 1; out = "Binding $p tidak ditemukan" } }
            if ($b.certificateHash -and -not (Test-Path "Cert:\LocalMachine\$($b.certificateStoreName)\$($b.certificateHash)")) { return @{ rc = 1; out = "Sertifikat binding $p tidak ada di store" } }
        }
        @{ rc = 0; out = "$($paths.Count) binding valid" }
    }.GetNewClosure()
    $s.reload = { @{ rc = 0; out = 'binding berlaku langsung' } }
    $s
}

# ------------------------------------------------------------- docker dan template kustom
function Find-Docker {
    if (-not (Get-Command docker -ErrorAction SilentlyContinue)) { return }
    $ids = @((Invoke-Native @('docker', 'ps', '-q')).out -split "`n" | Where-Object { $_ -match '^[0-9a-f]+$' })
    foreach ($id in $ids) {
        $c = @((Invoke-Native @('docker', 'inspect', $id)).out | ConvertFrom-Json)[0]
        $ports = @{}
        foreach ($p in $c.NetworkSettings.Ports.PSObject.Properties) { if ($p.Value) { $ports[($p.Name -split '/')[0]] = [int]$p.Value[0].HostPort } }
        $ip = @($c.NetworkSettings.Networks.PSObject.Properties | ForEach-Object { $_.Value.IPAddress } | Where-Object { $_ })[0]
        $ct = @{ name = $c.Name.TrimStart('/'); image = $c.Config.Image; ports = $ports; ip = $ip
                 project = $c.Config.Labels.'com.docker.compose.project'
                 mounts = @($c.Mounts | ForEach-Object { @{ src = $_.Source; dst = $_.Destination } }) }
        $sig = "$($c.Config.Image) $($c.Path) $($c.Args -join ' ')".ToLower(); $n = $ct.name
        if ($sig -match 'nginx') {
            $s = New-Service 'nginx' 'host' $ct
            $s.test = { Invoke-Native @('docker', 'exec', $n, 'nginx', '-t') }.GetNewClosure()
            $s.reload = { Invoke-Native @('docker', 'exec', $n, 'nginx', '-s', 'reload') }.GetNewClosure()
            Add-NginxSites $s (Invoke-Native @('docker', 'exec', $n, 'nginx', '-T')).out '/etc/nginx'
        } elseif ($sig -match 'httpd|apache') {
            $s = New-Service 'apache' 'host' $ct
            $s.test = { Invoke-Native @('docker', 'exec', $n, 'httpd', '-t') }.GetNewClosure()
            $s.reload = { Invoke-Native @('docker', 'exec', $n, 'httpd', '-k', 'graceful') }.GetNewClosure()
            $inc = (Invoke-Native @('docker', 'exec', $n, 'httpd', '-t', '-D', 'DUMP_INCLUDES')).out
            Add-ApacheSites $s @([regex]::Matches($inc, '(?m)^\s*\(\S+\)\s+(.+?)\s*$') | ForEach-Object { Read-SvcFile $s $_.Groups[1].Value }) '/usr/local/apache2'
        } else { continue }
        $s.testText = 'tes konfigurasi di dalam container'; $s.reloadText = 'reload di dalam container'
        $s
    }
}
function Find-Custom {
    foreach ($f in Get-ChildItem (Join-Path $Root 'custom.d') -Filter *.json -ErrorAction SilentlyContinue) {
        $t = Read-Text $f.FullName | ConvertFrom-Json
        if (@($t.files | Where-Object { -not (Test-Path -LiteralPath $_.path) }).Count) { continue }
        $s = New-Service 'custom' $t.slug $null
        $s.version = $t.hash; $s.wait = 60; $s.testText = $t.test_command; $s.reloadText = $t.reload_command
        $shell = if ($OnWindows) { 'powershell.exe' } else { 'pwsh' }
        $tc = $t.test_command; $rc = $t.reload_command
        $s.test = { Invoke-Native @($shell, '-NoProfile', '-Command', $tc) }.GetNewClosure()
        $s.reload = { Invoke-Native @($shell, '-NoProfile', '-Command', $rc) }.GetNewClosure()
        Add-Site $s @($t.domains) '' ([int]$t.port) @($t.files | ForEach-Object { @{ path = $_.path; role = $_.role } }) $null $null $null
        $s
    }
}
$script:Warnings = @()
function Get-AllService {
    foreach ($fn in 'Find-Iis', 'Find-Nginx', 'Find-Apache', 'Find-Tomcat', 'Find-Docker', 'Find-Custom') {
        try { & $fn } catch { $script:Warnings += "${fn}: $(Hide-Secret "$_")" }
    }
}

# ------------------------------------------------------------- transaksi
function Get-TxnDir([string]$id) {
    if ($id -notmatch '^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$') { throw 'id transaksi tidak sah' }
    Join-Path (Join-Path $Root 'txn') $id
}
function Save-State {
    $script:S.updated_at = Get-Epoch
    $tmp = "$Dir/state.tmp"
    [IO.File]::WriteAllText($tmp, (ConvertTo-Json $script:S -Depth 8), $Utf8)
    for ($i = 0; ; $i++) { try { Move-Item -LiteralPath $tmp "$Dir/state.json" -Force; break } catch { if ($i -gt 20) { throw }; Start-Sleep -Milliseconds 50 } }
}
function Add-Step($name, $status, $msg) {
    $script:S.events += @{ at = Get-Epoch; step = $name; status = $status; message = (Hide-Secret "$msg") }
    Save-State
}
function Read-State([string]$d) {
    for ($i = 0; ; $i++) { try { return (Read-Text "$d/state.json" | ConvertFrom-Json) } catch { if ($i -gt 20) { throw }; Start-Sleep -Milliseconds 50 } }
}
function Get-Decision { if (Test-Path "$Dir/decision") { (Read-Text "$Dir/decision").Trim() } else { $null } }
function Set-Decision([string]$v) {
    # CreateNew: keputusan pertama menang
    try {
        $f = [IO.File]::Open("$Dir/decision", [IO.FileMode]::CreateNew, [IO.FileAccess]::Write, [IO.FileShare]::None)
        try { $b = $Utf8.GetBytes($v); $f.Write($b, 0, $b.Length) } finally { $f.Dispose() }
    } catch [IO.IOException] { Start-Sleep -Milliseconds 200 }
    Get-Decision
}
function Protect-Dir([string]$d) {
    New-Item -ItemType Directory -Force $d | Out-Null
    if ($OnWindows) { Invoke-Native @('icacls', $d, '/inheritance:r', '/grant:r', '*S-1-5-18:(OI)(CI)F', '*S-1-5-32-544:(OI)(CI)F') | Out-Null }
}
function Test-Tls($work, [string]$field, [string]$step) {
    foreach ($w in $work) {
        foreach ($v in $w.verify) {
            $end = (Get-Epoch) + $w.svc.wait; $last = ''
            while ($true) {
                try { $fp = (Get-Handshake $v.host $v.port $v.sni).fp; if ($fp -eq $v[$field]) { break }; $last = "fingerprint aktif $($fp.Substring(0,16)) tidak sama" } catch { $last = "$_" }
                if ((Get-Epoch) -gt $end) { Add-Step $step 'failed' "$($v.host):$($v.port) ($($v.sni)): $last"; throw "Verifikasi handshake $($w.svc.key) port $($v.port) gagal" }
                Start-Sleep 1
            }
            Add-Step $step 'ok' "$($v.host):$($v.port) SNI $($v.sni) cocok"
        }
        if ($w.svc.service -and (Get-Service $w.svc.service).Status -ne 'Running') { throw "Service $($w.svc.service) tidak berjalan" }
    }
}
function Resolve-Work($plan) {
    Add-Step 'resolve' 'running' 'Mencocokkan rencana dengan konfigurasi server saat ini'
    $all = @(Get-AllService)
    $work = @()
    foreach ($t in $plan.targets) {
        $svc = @($all | Where-Object { $_.key -eq $t.service_key })[0]
        if (-not $svc) { throw "Service $($t.service_key) tidak lagi ditemukan" }
        $files = @()
        foreach ($f in $t.files) {
            $hit = $null
            foreach ($s in $svc.sites) { if (-not $s.manual) { foreach ($x in $s.files) { if ($x.path -eq $f.path -and $x.role -eq $f.role) { $hit = $s } } } }
            if (-not $hit) { throw "Path $($f.path) bukan sertifikat aktif milik $($svc.key)" }
            if (-not @($files | Where-Object { $_.path -eq $f.path }).Count) { $files += @{ path = $f.path; role = $f.role; secret = $hit.secret } }
        }
        $verify = @()
        foreach ($v in $t.verify) {
            $paths = @($files | ForEach-Object { $_.path })
            $site = @($svc.sites | Where-Object { $_.port -eq $v.port -and @($_.files | Where-Object { $paths -contains $_.path }).Count })[0]
            if (-not $site) { throw "Port $($v.port) tidak memakai sertifikat ini pada $($svc.key)" }
            $exp = if ($v.expected) { $v.expected } else { $plan.fingerprint }
            $verify += @{ host = $site.local_host; port = $site.local_port; sni = $v.sni; site_port = $v.port; expected = $exp; baseline = $null }
        }
        $work += @{ svc = $svc; files = $files; verify = $verify }
    }
    if (-not $work.Count) { throw 'Rencana kosong' }
    Add-Step 'resolve' 'ok' "$($work.Count) service cocok"
    , $work
}
function Assert-Running($work) {
    # Service mati tidak bisa memuat sertifikat baru; port-nya mungkin dilayani proses lain di luar service
    foreach ($w in $work) {
        if (-not $w.svc.service) { continue }
        $st = (Get-Service -Name $w.svc.service).Status
        if ($st -ne 'Running') { throw "Service $($w.svc.service) tidak berjalan (status: $st). Bila web tetap terbuka, berarti dilayani program lain, misalnya Apache dari XAMPP Control Panel. Hentikan program itu, nyalakan service, lalu ulangi" }
    }
}
function Test-Config($work) {
    foreach ($w in $work) {
        $r = if ($w.svc.test) { & $w.svc.test } else { @{ rc = 0; out = '' } }
        $st = if ($r.rc) { 'failed' } else { 'ok' }
        Add-Step 'config_test' $st "$($w.svc.key): $(Get-Tail $r.out 10)"
        if ($r.rc) { throw "Tes konfigurasi $($w.svc.key) gagal" }
    }
}
function Invoke-Reload($work) {
    foreach ($w in $work) {
        $r = & $w.svc.reload
        $st = if ($r.rc) { 'failed' } else { 'ok' }
        Add-Step 'reload' $st "$($w.svc.key): $(Get-Tail $r.out)"
        if ($r.rc) { throw "Reload $($w.svc.key) gagal" }
    }
}
function Get-NewContent($plan, $work) {
    # hashtable path -> byte[] untuk file, atau thumbprint untuk binding IIS
    $out = [ordered]@{}
    $man = $null
    if ($plan.restore_of) { $src = Join-Path (Join-Path $Root 'backup') $plan.restore_of; $man = Read-Text "$src/manifest.json" | ConvertFrom-Json }
    foreach ($w in $work) {
        foreach ($f in $w.files) {
            if ($man) {
                $m = @($man.files | Where-Object { $_.path -eq $f.path })[0]
                if (-not $m) { throw "Backup $($plan.restore_of) tidak memuat $($f.path)" }
                if ($f.role -eq 'binding') { $out[$f.path] = @{ thumb = $m.thumb; store = $m.store } } else { $out[$f.path] = [IO.File]::ReadAllBytes("$src/$($m.file)") }
            } elseif ($f.role -eq 'binding') { $out[$f.path] = @{ import = $true; store = 'My' } }
            elseif ($f.role -eq 'keystore') {
                $res = "$Dir/keystore.out"; Remove-Item $res -ErrorAction SilentlyContinue
                $ty = if ($f.secret.type -eq 'JKS') { 'JKS' } else { 'PKCS12' }
                $r = Invoke-Native @($f.secret.keytool, '-importkeystore', '-noprompt', '-srckeystore', "$Dir/cert.pfx", '-srcstoretype', 'PKCS12',
                    '-srcalias', 'ssl', '-destalias', $f.secret.alias, '-destkeystore', $res, '-deststoretype', $ty,
                    '-srcstorepass:env', 'PFXPW', '-deststorepass:env', 'KSPW', '-destkeypass:env', 'KSPW') @{ PFXPW = (Read-Text "$Dir/pfx.pass").Trim(); KSPW = $f.secret.password }
                if ($r.rc) { throw "Gagal membuat keystore: $(Get-Tail $r.out 5)" }
                $out[$f.path] = [IO.File]::ReadAllBytes($res); Remove-Item $res
            } else { $out[$f.path] = [IO.File]::ReadAllBytes("$Dir/$($Material[$f.role])") }
        }
    }
    $out
}
function Set-Binding([string]$path, [string]$thumb, [string]$store) { (Get-IisBinding $path).AddSslCertificate($thumb, $store) }
function Install-Content($contents) {
    foreach ($p in $contents.Keys) {
        $c = $contents[$p]
        if ($c -is [byte[]]) { Write-InPlace $p $c; continue }
        if ($c.import) {
            $pw = ConvertTo-SecureString (Read-Text "$Dir/pfx.pass").Trim() -AsPlainText -Force
            $before = @(Get-ChildItem Cert:\LocalMachine\My | ForEach-Object { $_.Thumbprint })
            $imp = @(Import-PfxCertificate -FilePath "$Dir/cert.pfx" -CertStoreLocation Cert:\LocalMachine\My -Password $pw | Where-Object { $_.HasPrivateKey })[0]
            $c.thumb = $imp.Thumbprint
            if ($before -notcontains $imp.Thumbprint) { $script:S.imported = $imp.Thumbprint; Save-State }
        }
        Set-Binding $p $c.thumb $c.store
    }
}
function Invoke-Rollback($work, [string]$bk) {
    $script:S.state = 'rolling_back'; Add-Step 'rollback' 'running' 'Mengembalikan dari backup'
    try {
        $man = Read-Text "$bk/manifest.json" | ConvertFrom-Json
        foreach ($m in $man.files) {
            if ($m.thumb) { Set-Binding $m.path $m.thumb $m.store } else { Write-InPlace $m.path ([IO.File]::ReadAllBytes("$bk/$($m.file)")) }
        }
        Test-Config $work
        if (@($script:S.events | Where-Object { $_.step -eq 'reload' }).Count) { Invoke-Reload $work }
        Test-Tls $work 'baseline' 'rollback_verify'
        if ($script:S.imported) { Remove-Item "Cert:\LocalMachine\My\$($script:S.imported)" -DeleteKey -ErrorAction SilentlyContinue }
    } catch { Add-Step 'rollback' 'failed' "$_. Backup tetap ada di $bk"; $script:S.state = 'rollback_failed'; Save-State; return }
    Add-Step 'rollback' 'ok' 'Sertifikat lama aktif kembali'; $script:S.state = 'rolled_back'; Save-State
}
function Invoke-Txn([string]$id) {
    $script:Dir = Get-TxnDir $id; $bk = Join-Path (Join-Path $Root 'backup') $id
    $script:S = @{ id = $id; state = 'running'; pid = $PID; events = @(); updated_at = 0 }
    Save-State
    $plan = Read-Text "$Dir/plan.json" | ConvertFrom-Json
    $changed = $false; $work = @(); $mutex = New-Object Threading.Mutex($false, 'Global\SslUpdaterTxn')
    try { [void]$mutex.WaitOne() } catch [Threading.AbandonedMutexException] { }
    try {
        $work = Resolve-Work $plan
        Add-Step 'precheck' 'running' 'Memeriksa kondisi awal'
        Assert-Running $work
        Test-Config $work
        $base = @{}
        foreach ($w in $work) { foreach ($v in $w.verify) {
            try { $v.baseline = (Get-Handshake $v.host $v.port $v.sni).fp } catch { throw "Handshake awal ke $($v.host):$($v.port) gagal: $_" }
            $base["$($w.svc.key)|$($v.port)|$($v.sni)"] = $v.baseline } }
        $script:S.baseline = $base
        $script:S.previous = @(foreach ($w in $work) { foreach ($v in $w.verify) { @{ service_key = $w.svc.key; port = $v.site_port; sni = $v.sni; fingerprint = $v.baseline } } })
        Add-Step 'precheck' 'ok' 'Tes konfigurasi dan handshake awal berhasil'
        $contents = Get-NewContent $plan $work
        if ($plan.dry_run) {
            foreach ($p in $contents.Keys) { Add-Step 'install' 'skipped' "Akan mengganti $p" }
            $script:S.state = 'dry_run_ok'; Save-State; return
        }
        Add-Step 'backup' 'running' 'Membuat backup'
        Protect-Dir $bk
        $man = @(); $i = 0
        foreach ($p in $contents.Keys) {
            if ($contents[$p] -is [byte[]]) {
                $n = '{0:d3}.bak' -f $i; [IO.File]::Copy($p, "$bk/$n")
                if ((Get-Sha ([IO.File]::ReadAllBytes($p))) -ne (Get-Sha ([IO.File]::ReadAllBytes("$bk/$n")))) { throw 'Verifikasi backup gagal' }
                $man += @{ path = $p; file = $n }
            } else {
                $b = Get-IisBinding $p
                if (-not $b.certificateHash) { throw "Binding $p belum punya sertifikat untuk dicadangkan" }
                $man += @{ path = $p; thumb = $b.certificateHash; store = $b.certificateStoreName }
            }
            $i++
        }
        [IO.File]::WriteAllText("$bk/manifest.json", (ConvertTo-Json @{ id = $id; files = $man; baseline = $base } -Depth 6), $Utf8)
        $script:S.backup = $bk; Add-Step 'backup' 'ok' "$i item disimpan di $bk"
        $changed = $true
        Add-Step 'install' 'running' 'Memasang sertifikat'
        Install-Content $contents
        Add-Step 'install' 'ok' "$i item diganti"
        Test-Config $work
        Invoke-Reload $work
        Test-Tls $work 'expected' 'local_verify'
        $wait = [Math]::Max(10, [Math]::Min([int]$plan.commit_timeout, 900))
        $script:S.state = 'awaiting_commit'; Add-Step 'await_commit' 'running' "Menunggu konfirmasi verifikasi luar, maksimal $wait detik"
        $end = (Get-Epoch) + $wait
        while ((Get-Epoch) -lt $end -and -not (Get-Decision)) { Start-Sleep -Milliseconds 300 }
        $d = Get-Decision; if (-not $d) { $d = Set-Decision 'timeout' }
        if ($d -eq 'timeout') { throw 'Tidak ada konfirmasi sampai batas waktu' }
        if ($d -ne 'commit') { throw 'Verifikasi dari luar gagal' }
        $script:S.state = 'committed'; Add-Step 'await_commit' 'ok' 'Perubahan dikonfirmasi'
    } catch {
        $script:S.error = Hide-Secret "$_"
        if (-not $changed) { $script:S.state = 'failed'; Add-Step 'abort' 'failed' "$_. Tidak ada yang diubah."; return }
        Add-Step 'failure' 'failed' "$_"
        $logs = @($work | ForEach-Object { $_.svc.logs } | Where-Object { $_ } | ForEach-Object { Get-ChildItem $_ -ErrorAction SilentlyContinue | Sort-Object LastWriteTime | Select-Object -Last 1 } | ForEach-Object { Get-Content $_.FullName -Tail 40 })
        $script:S.diagnostics = Get-Tail ($logs -join "`n") 60; Save-State
        Invoke-Rollback $work $bk
    } finally {
        foreach ($n in @($Material.Values) + @('cert.pfx', 'pfx.pass')) { Remove-Item "$Dir/$n" -Force -ErrorAction SilentlyContinue }
        $days = if ($plan.retention_days) { [int]$plan.retention_days } else { 30 }
        foreach ($r in 'backup', 'txn') { Get-ChildItem (Join-Path $Root $r) -Directory -ErrorAction SilentlyContinue | Where-Object { $_.Name -ne $id -and $_.LastWriteTime -lt (Get-Date).AddDays(-$days) } | Remove-Item -Recurse -Force }
        $mutex.ReleaseMutex()
    }
}
function Restore-Dead([string]$id) {
    $script:Dir = Get-TxnDir $id; $st = Read-State $Dir
    if ($Terminal -contains $st.state) { return }
    $p = if ($st.pid) { Get-Process -Id $st.pid -ErrorAction SilentlyContinue } else { $null }
    if (($p -and $p.ProcessName -match 'powershell|pwsh') -or ((Get-Epoch) - $st.updated_at) -lt 30) { return }
    $script:S = @{}; foreach ($x in $st.PSObject.Properties) { $script:S[$x.Name] = $x.Value }
    $script:S.events = @($st.events); $script:S.error = 'Proses di server terhenti sebelum selesai'
    $bk = Join-Path (Join-Path $Root 'backup') $id
    if (-not (Test-Path "$bk/manifest.json")) { $script:S.state = 'failed'; Save-State; return }
    $work = Resolve-Work (Read-Text "$Dir/plan.json" | ConvertFrom-Json)
    foreach ($w in $work) { foreach ($v in $w.verify) { $v.baseline = $st.baseline."$($w.svc.key)|$($v.port)|$($v.sni)" } }
    Add-Step 'reload' 'ok' 'dipaksa saat pemulihan'
    Invoke-Rollback $work $bk
}
function Start-Txn([string]$stage) {
    $plan = Read-Text "$stage/plan.json" | ConvertFrom-Json
    $d = Get-TxnDir $plan.id
    if (Test-Path $d) { throw "Transaksi $($plan.id) sudah pernah ada" }
    foreach ($x in Get-ChildItem (Join-Path $Root 'txn') -Directory -ErrorAction SilentlyContinue) {
        try { Restore-Dead $x.Name } catch { }
        if ($Terminal -notcontains (Read-State $x.FullName).state) { throw 'Transaksi lain sedang berjalan di server ini' }
    }
    Protect-Dir $d
    foreach ($n in @('plan.json', 'cert.pfx', 'pfx.pass') + @($Material.Values)) { if (Test-Path "$stage/$n") { Copy-Item "$stage/$n" "$d/$n" } }
    Remove-Item $stage -Recurse -Force
    $script:Dir = $d; $script:S = @{ id = $plan.id; state = 'queued'; events = @(); updated_at = 0 }; Save-State
    if ($OnWindows) {
        # Proses lewat WMI tidak ikut mati saat sesi WinRM terputus
        $cl = "powershell.exe -NoProfile -NonInteractive -ExecutionPolicy Bypass -File `"$PSCommandPath`" run $($plan.id)"
        $r = Invoke-CimMethod Win32_Process -MethodName Create -Arguments @{ CommandLine = $cl }
        if ($r.ReturnValue) { throw "Gagal memulai transaksi (kode $($r.ReturnValue))" }
    } else { Start-Process pwsh -ArgumentList '-NoProfile', '-File', $PSCommandPath, 'run', $plan.id -RedirectStandardOutput /dev/null | Out-Null }
    @{ id = $plan.id; state = 'queued' }
}

try {
    $res = switch ($Command) {
        'version' { @{ version = $Version; custom = @(Get-ChildItem (Join-Path $Root 'custom.d') -Filter *.json -ErrorAction SilentlyContinue | ForEach-Object { (Read-Text $_.FullName | ConvertFrom-Json).hash }) } }
        'detect' {
            $list = @(Get-AllService | ForEach-Object {
                $s = $_; $img = $null; $cn = $null; $pr = $null
                if ($s.container) { $img = $s.container.image; $cn = $s.container.name; $pr = $s.container.project }
                @{ key = $s.key; adapter = $s.adapter; name = $s.name; version = $s.version; container = $cn; image = $img; compose_project = $pr
                   test_command = $s.testText; reload_command = $s.reloadText; notes = @($s.notes)
                   sites = @($s.sites | ForEach-Object { $h = $_.Clone(); $h.Remove('secret'); $h.Remove('sig'); $h }) } })
            @{ version = $Version; services = $list; warnings = @($script:Warnings); unknown = @(); hostname = [Net.Dns]::GetHostName() }
        }
        'start' { Start-Txn $Arg }
        'run' { Invoke-Txn $Arg; @{} }
        { @('status', 'commit', 'rollback') -contains $_ } {
            $script:Dir = Get-TxnDir $Arg
            if ($Command -eq 'status') { Restore-Dead $Arg; Read-State (Get-TxnDir $Arg) }
            else {
                $st = Read-State $Dir
                if ($st.state -ne 'awaiting_commit') { throw "Transaksi tidak sedang menunggu keputusan (status $($st.state))" }
                [void](Set-Decision $Command)
                for ($i = 0; $i -lt 20; $i++) { $st = Read-State $Dir; if ($st.state -ne 'awaiting_commit') { break }; Start-Sleep -Milliseconds 300 }
                $st
            }
        }
        default { throw 'pemakaian: ssl-txn.ps1 version|detect|start DIR|status ID|commit ID|rollback ID' }
    }
    ConvertTo-Json $res -Depth 10 -Compress
} catch {
    ConvertTo-Json @{ error = (Hide-Secret "$_") } -Compress
    exit 1
}
