# Mendaftarkan task "IRESIS - Sinkron resi INSTANT" di Windows Task Scheduler: tiap 5 menit.
# Jalankan sekali:  powershell -ExecutionPolicy Bypass -File scripts\daftar_task_sinkron_resi_instant.ps1
# Aman dijalankan ulang (task ditimpa). Pukul 03.00-07.00 cron-nya sendiri menolak jalan (pemindahan video ke HDD).
$nama = 'IRESIS - Sinkron resi INSTANT'
$aksi = New-ScheduledTaskAction -Execute 'wscript.exe' -Argument 'C:\xampp\htdocs\new-iresis\scripts\sinkron_resi_instant_senyap.vbs'
$pemicu = New-ScheduledTaskTrigger -Once -At '00:00' -RepetitionInterval (New-TimeSpan -Minutes 5)
$setelan = New-ScheduledTaskSettingsSet -MultipleInstances IgnoreNew -StartWhenAvailable `
    -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries -ExecutionTimeLimit (New-TimeSpan -Minutes 4)
Register-ScheduledTask -TaskName $nama -Action $aksi -Trigger $pemicu -Settings $setelan `
    -Description 'Ganti resi sementara INSTANT- dengan resi asli Jubelio + ganti nama berkas video (Cron::sinkron_resi_instant). Log: logs\cron_sinkron_resi_instant.log' `
    -Force | Out-Null
Get-ScheduledTask -TaskName $nama | Get-ScheduledTaskInfo | Format-List TaskName, NextRunTime
