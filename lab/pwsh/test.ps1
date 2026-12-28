$ErrorActionPreference = 'Stop'
$h = '/helpers/ssl-txn.ps1'; $env:SSL_TXN_ROOT = '/data'; $env:SSL_TXN_NGINX = '/usr/sbin/nginx'; $env:SSL_TXN_NGINX_PREFIX = '/w'
$fail = 0
function Check($name, $ok) { if ($ok) { "LULUS $name" } else { "GAGAL $name"; $script:fail++ } }
function New-Cert($d, $days) { mkdir -p $d | Out-Null; & openssl req -x509 -newkey rsa:2048 -nodes -days $days -subj /CN=app.lab.test -addext 'subjectAltName=DNS:app.lab.test' -keyout "$d/key.pem" -out "$d/cert.pem" 2>$null }
function Fp($f) { ((& openssl x509 -in $f -noout -fingerprint -sha256) -replace '.*=|:', '').ToLower() }
function Live { ('' | & openssl s_client -connect 127.0.0.1:443 -servername app.lab.test 2>$null | & openssl x509 -noout -fingerprint -sha256).Split('=')[1].Replace(':', '').ToLower() }
function Txn { & pwsh -NoProfile -File $h @args | ConvertFrom-Json }
mkdir -p /w/conf /w/logs
New-Cert /w/tls 20; New-Cert /new 90; New-Cert /other 90
Set-Content /w/conf/nginx.conf "events {}`nhttp { server { listen 443 ssl; server_name app.lab.test; ssl_certificate ../tls/cert.pem; ssl_certificate_key `"../tls/key.pem`"; } }"
# Distro Linux memakai /etc/nginx/nginx.conf, arahkan ke konfigurasi uji
Set-Content /etc/nginx/nginx.conf ((Get-Content /w/conf/nginx.conf -Raw) -replace '\.\./tls', '/w/tls')
& nginx -p /w
$d = Txn detect
$site = $d.services[0].sites[0]
Check 'deteksi nginx' ($d.services[0].adapter -eq 'nginx' -and $site.port -eq 443 -and $site.files.Count -eq 2 -and $site.domains[0] -eq 'app.lab.test')
Check 'deteksi tidak memuat key' (-not (($d | ConvertTo-Json -Depth 10) -match 'PRIVATE KEY'))
function Start-Case($id, $certDir, $keyDir, $extra = @{}) {
    mkdir -p "/stage-$id" | Out-Null
    Copy-Item "$certDir/cert.pem" "/stage-$id/fullchain.pem"; Copy-Item "$keyDir/key.pem" "/stage-$id/key.pem"
    $p = @{ id = $id; commit_timeout = 10; retention_days = 30; fingerprint = (Fp "$certDir/cert.pem"); targets = @(@{ service_key = $d.services[0].key
        files = @($site.files | ForEach-Object { @{ path = $_.path; role = $_.role } }); verify = @(@{ port = 443; sni = 'app.lab.test' }) }) }
    foreach ($k in $extra.Keys) { $p[$k] = $extra[$k] }
    ConvertTo-Json $p -Depth 8 | Set-Content "/stage-$id/plan.json"
    Txn start "/stage-$id"
}
function Wait-State($id, $states) { for ($i = 0; $i -lt 60; $i++) { $s = Txn status $id; if ($states -contains $s.state) { return $s }; Start-Sleep 1 }; $s }
$end = 'committed', 'rolled_back', 'rollback_failed', 'failed', 'dry_run_ok'
$old = Live
$null = Start-Case 'dry' /new /new @{ dry_run = $true }; $s = Wait-State 'dry' $end
Check 'dry-run tanpa perubahan' ($s.state -eq 'dry_run_ok' -and (Live) -eq $old)
$null = Start-Case 'bad' /new /other; $s = Wait-State 'bad' $end
Check 'key tidak cocok di-rollback' ($s.state -eq 'rolled_back' -and (Live) -eq $old)
$null = Start-Case 'timeout' /new /new; $s = Wait-State 'timeout' $end
Check 'tanpa konfirmasi di-rollback' ($s.state -eq 'rolled_back' -and (Live) -eq $old)
$null = Start-Case 'good' /new /new; $s = Wait-State 'good' ($end + 'awaiting_commit')
Check 'menunggu konfirmasi' ($s.state -eq 'awaiting_commit'); $null = Txn commit good; $s = Wait-State 'good' $end
Check 'berhasil pasang' ($s.state -eq 'committed' -and (Live) -eq (Fp /new/cert.pem) -and $s.previous[0].fingerprint -eq $old)
Check 'key sementara dihapus' (-not (Get-ChildItem /data/txn -Recurse -Filter *.pem))
$null = Start-Case 'back' /new /new @{ restore_of = 'good'; fingerprint = $old }; $s = Wait-State 'back' ($end + 'awaiting_commit'); $null = Txn commit back; $s = Wait-State 'back' $end
Check 'pemulihan dari backup' ($s.state -eq 'committed' -and (Live) -eq $old)
if ($s.state -ne 'committed') { $s | ConvertTo-Json -Depth 6 }
$r = & pwsh -NoProfile -File $h status '../x' | ConvertFrom-Json
Check 'id tidak sah ditolak' ([bool]$r.error)
# Fungsi diuji langsung karena service Windows tidak ada di container ini
$ast = [Management.Automation.Language.Parser]::ParseFile($h, [ref]$null, [ref]$null)
$ast.FindAll({ param($n) $n -is [Management.Automation.Language.FunctionDefinitionAst] -and @('Get-ServerName', 'Assert-Running') -contains $n.Name }, $true) | ForEach-Object { . ([scriptblock]::Create($_.Extent.Text)) }
$bad = @('https://a.test/', 'https://a.test:443', 'HTTPS://a.test:443/x', 'a.test:443', 'a.test') | Where-Object { (Get-ServerName $_) -ne 'a.test' }
Check 'ServerName berbentuk URL' (-not $bad -and (Get-ServerName '*.a.test') -eq '*.a.test')
$script:st = 'Stopped'
function Get-Service($Name) { @{ Status = $script:st } }
function Get-Refusal($svc) { try { Assert-Running @(@{ svc = $svc }); '' } catch { "$_" } }
Check 'service mati ditolak' ((Get-Refusal @{ service = 'Apache2.4' }) -match 'Apache2.4 tidak berjalan')
Check 'tanpa service dilewati' ((Get-Refusal @{ service = $null }) -eq '')
$script:st = 'Running'
Check 'service berjalan diterima' ((Get-Refusal @{ service = 'Apache2.4' }) -eq '')
$run = $ast.Find({ param($n) $n -is [Management.Automation.Language.FunctionDefinitionAst] -and $n.Name -eq 'Invoke-Txn' }, $true).Extent.Text
Check 'pemeriksaan service sebelum file diganti' ($run.IndexOf('Assert-Running') -ge 0 -and $run.IndexOf('Assert-Running') -lt $run.IndexOf('Install-Content'))
exit $fail
