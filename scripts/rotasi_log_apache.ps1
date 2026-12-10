# rotasi_log_apache.ps1 - sekali jalan (10 Des 2026): log Apache jadi berganti harian lewat rotatelogs,
# log lama (access.log 1,3 GB, ssl_request.log 0,84 GB) disingkirkan ke D:\arsip-log-apache.
# ThreadsPerChild TIDAK diubah (lihat docs/OPTIMASI_PACKER_WEBCAM_TAHAP1.md).
#
# HARUS dijalankan dari PowerShell "Run as administrator" (mengontrol service Apache2.4):
#   powershell -ExecutionPolicy Bypass -File C:\xampp\htdocs\new-iresis\scripts\rotasi_log_apache.ps1
# Jendela aman: 12.10-13.00 (task Upload retur 12.00 selesai +-12.06). Di luar itu skrip menolak
# kecuali diberi -Paksa. Gagal di tahap mana pun = konfigurasi dikembalikan dan Apache dinyalakan lagi.
param([switch]$Paksa)

$ErrorActionPreference = 'Stop'
$apache = 'C:\xampp\apache'
$conf   = "$apache\conf\httpd.conf"
$ssl    = "$apache\conf\extra\httpd-ssl.conf"
$logs   = "$apache\logs"
$arsip  = 'D:\arsip-log-apache'
$ts     = Get-Date -Format 'yyyyMMdd-HHmmss'
$cad    = "$apache\conf\backup-rotasi-$ts"

function Cek-Web {
    try { return (Invoke-WebRequest -Uri 'http://localhost/new-iresis/login' -UseBasicParsing -TimeoutSec 15).StatusCode -eq 200 } catch { return $false }
}
function Pulihkan {
    Write-Host 'PULIHKAN konfigurasi lama...' -ForegroundColor Yellow
    Copy-Item "$cad\httpd.conf" $conf -Force
    Copy-Item "$cad\httpd-ssl.conf" $ssl -Force
}

if (-not ([Security.Principal.WindowsPrincipal][Security.Principal.WindowsIdentity]::GetCurrent()).IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) {
    Write-Host 'Jalankan dari PowerShell Run as administrator.' -ForegroundColor Red; exit 2
}

$jam = Get-Date
if (-not $Paksa -and ($jam.TimeOfDay -lt [TimeSpan]'12:10:00' -or $jam.TimeOfDay -ge [TimeSpan]'13:00:00')) {
    Write-Host 'Di luar jendela 12.10-13.00. Tambahkan -Paksa bila memang mau jalan sekarang.' -ForegroundColor Red; exit 3
}

$retur = Get-ScheduledTask -TaskName 'IRESIS - Upload retur penjualan' -ErrorAction SilentlyContinue
if ($retur -and $retur.State -eq 'Running') {
    Write-Host 'Task Upload retur penjualan masih berjalan. Tunggu selesai, lalu ulangi.' -ForegroundColor Red; exit 4
}

# 1. cadangan. Bila konfigurasi SUDAH berisi rotatelogs (jalan sebelumnya berhenti sebelum restart),
#    pakai cadangan tertua sebagai asli dan lewati pengubahan.
$a = Get-Content $conf -Raw
$b = Get-Content $ssl -Raw
$sudah = ($a -match 'rotatelogs') -and ($b -match 'rotatelogs')
if ($sudah) {
    $lama = Get-ChildItem "$apache\conf" -Directory -Filter 'backup-rotasi-*' | Sort-Object Name | Select-Object -First 1
    if (-not $lama) { Write-Host 'Konfigurasi sudah rotatelogs tetapi cadangan asli tidak ada; dibatalkan.' -ForegroundColor Red; exit 5 }
    $cad = $lama.FullName
    Write-Host "Konfigurasi sudah berisi rotatelogs; memakai cadangan asli: $cad"
} else {
    New-Item -ItemType Directory -Path $cad | Out-Null
    Copy-Item $conf "$cad\httpd.conf"; Copy-Item $ssl "$cad\httpd-ssl.conf"
    Write-Host "Cadangan konfigurasi: $cad"
}

# 2. ubah konfigurasi (hanya dua baris CustomLog)
$a2 = $a.Replace('CustomLog "logs/access.log" combined', 'CustomLog "|bin/rotatelogs.exe -l logs/access-%Y-%m-%d.log 86400" combined')
$b2 = $b.Replace('CustomLog "C:/xampp/apache/logs/ssl_request.log" \', 'CustomLog "|C:/xampp/apache/bin/rotatelogs.exe -l C:/xampp/apache/logs/ssl_request-%Y-%m-%d.log 86400" \')
if (-not $sudah) {
    if ($a2 -eq $a -or $b2 -eq $b) { Write-Host 'Baris CustomLog tidak ditemukan persis; dibatalkan, tidak ada yang diubah.' -ForegroundColor Red; exit 5 }
    [IO.File]::WriteAllText($conf, $a2, (New-Object Text.UTF8Encoding $false))
    [IO.File]::WriteAllText($ssl,  $b2, (New-Object Text.UTF8Encoding $false))
}

# httpd -t menulis "Syntax OK" ke stderr; lewat cmd supaya PowerShell tidak menganggapnya error (jalan 12.10 mati di sini).
$uji = cmd /c "`"$apache\bin\httpd.exe`" -t 2>&1" | Out-String
if ($uji -notmatch 'Syntax OK') { Write-Host $uji; Pulihkan; Write-Host 'Sintaks gagal; dipulihkan, Apache tidak disentuh.' -ForegroundColor Red; exit 6 }
Write-Host 'Sintaks konfigurasi baru OK.'

# 3. hentikan, singkirkan log lama (rename = instan, satu drive), nyalakan
Stop-Service Apache2.4 -Force
(Get-Service Apache2.4).WaitForStatus('Stopped', [TimeSpan]'00:00:40')
Rename-Item "$logs\access.log"      "access-sebelum-rotasi-$ts.log"      -ErrorAction SilentlyContinue
Rename-Item "$logs\ssl_request.log" "ssl_request-sebelum-rotasi-$ts.log" -ErrorAction SilentlyContinue
Start-Service Apache2.4
Start-Sleep 5

# 4. periksa; gagal = pulihkan konfigurasi lama dan nyalakan lagi
$ok = ((Get-Service Apache2.4).Status -eq 'Running') -and (Cek-Web)
if (-not $ok) {
    Write-Host 'Apache tidak sehat setelah restart.' -ForegroundColor Red
    Stop-Service Apache2.4 -Force -ErrorAction SilentlyContinue
    Pulihkan
    Start-Service Apache2.4
    Start-Sleep 5
    Write-Host ("Setelah pemulihan: layanan {0}, login {1}" -f (Get-Service Apache2.4).Status, (Cek-Web)) -ForegroundColor Yellow
    exit 7
}
Write-Host 'Apache hidup, login produksi 200.' -ForegroundColor Green
Start-Sleep 3
Get-ChildItem $logs | Where-Object { $_.Name -match '^(access|ssl_request)-20\d\d-' } | Select-Object Name, Length | Format-Table -AutoSize

# 5. pindahkan log lama ke HDD (Apache sudah hidup; lintas drive butuh waktu)
New-Item -ItemType Directory -Path $arsip -Force | Out-Null
Get-ChildItem $logs -Filter '*-sebelum-rotasi-*.log' | ForEach-Object {
    Write-Host "Memindahkan $($_.Name) ke $arsip ..."
    Move-Item $_.FullName $arsip
}
Write-Host "Selesai. Cadangan konfigurasi lama ada di $cad" -ForegroundColor Green
