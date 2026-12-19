' sinkron_resi_instant_senyap.vbs - pembungkus agar `php index.php cron sinkron_resi_instant`
' jalan tanpa jendela konsol. Dipakai Task Scheduler "IRESIS - Sinkron resi INSTANT" (tiap 5 menit, 07.00-22.59).
' Mengganti resi sementara INSTANT- dengan resi asli dari Jubelio dan mengganti nama berkas video-nya (docs/SPX_INSTANT.md).
' Log: logs\cron_sinkron_resi_instant.log
Dim sh: Set sh = CreateObject("WScript.Shell")
sh.CurrentDirectory = "C:\xampp\htdocs\new-iresis"
WScript.Quit sh.Run("cmd.exe /c ""C:\xampp\php\php.exe index.php cron sinkron_resi_instant >> logs\cron_sinkron_resi_instant.log 2>&1""", 0, True)
