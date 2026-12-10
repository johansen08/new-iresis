' audit_video_senyap.vbs - pembungkus agar `php index.php cron audit_video` jalan tanpa jendela konsol.
' Dipakai Task Scheduler "IRESIS - Audit video harian" (07.20; audit rekaman kemarin, baca-saja).
' Log ringkas: logs\cron_audit_video.log; hasil: logs\audit_video\audit_YYYY-MM-DD.json
Dim sh: Set sh = CreateObject("WScript.Shell")
sh.CurrentDirectory = "C:\xampp\htdocs\new-iresis"
WScript.Quit sh.Run("cmd.exe /c ""C:\xampp\php\php.exe index.php cron audit_video >> logs\cron_audit_video.log 2>&1""", 0, True)
