' pindah_video_senyap.vbs - pembungkus agar `php index.php cron pindah_video` jalan tanpa jendela konsol.
' Dipakai Task Scheduler "IRESIS - Pindah video ke HDD" (23.00 dan 04.00).
' Log: logs\cron_pindah_video.log
Dim sh: Set sh = CreateObject("WScript.Shell")
sh.CurrentDirectory = "C:\xampp\htdocs\new-iresis"
WScript.Quit sh.Run("cmd.exe /c ""C:\xampp\php\php.exe index.php cron pindah_video >> logs\cron_pindah_video.log 2>&1""", 0, True)
