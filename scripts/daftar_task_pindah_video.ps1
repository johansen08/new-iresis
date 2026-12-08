# Mendaftarkan task "IRESIS - Pindah video ke HDD" di Windows Task Scheduler: 23.00 dan 04.00.
# Jalankan sekali:  powershell -ExecutionPolicy Bypass -File scripts\daftar_task_pindah_video.ps1
# Aman dijalankan ulang (task ditimpa). Di luar 23.00-06.00 cron-nya sendiri menolak jalan.
$nama = 'IRESIS - Pindah video ke HDD'
$aksi = New-ScheduledTaskAction -Execute 'wscript.exe' -Argument 'C:\xampp\htdocs\new-iresis\scripts\pindah_video_senyap.vbs'
$pemicu = @((New-ScheduledTaskTrigger -Daily -At '23:00'), (New-ScheduledTaskTrigger -Daily -At '04:00'))
$setelan = New-ScheduledTaskSettingsSet -MultipleInstances IgnoreNew -StartWhenAvailable `
    -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries -ExecutionTimeLimit (New-TimeSpan -Hours 7)
Register-ScheduledTask -TaskName $nama -Action $aksi -Trigger $pemicu -Settings $setelan `
    -Description 'Pindahkan video packing dari SSD ke HDD di luar jam kerja (Cron::pindah_video). Log: logs\cron_pindah_video.log' `
    -Force | Out-Null
Get-ScheduledTask -TaskName $nama | Get-ScheduledTaskInfo | Format-List TaskName, NextRunTime
