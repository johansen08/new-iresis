<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * Catatan waktu respons endpoint packer webcam (docs/RANCANGAN_OPTIMASI_PACKER_WEBCAM.md, Tahap 0).
 * Mati bawaan; nyalakan 'waktu_packer_aktif' => TRUE di secrets.php. Satu baris per request di
 * application/logs/waktu_packer.log:
 *   tanggal jam PC endpoint total_ms boot_ms mem_mb query=N http=KODE [fase=nama:ms,...]
 * boot_ms = dari request diterima sampai constructor selesai; fase = ms sejak request diterima.
 * Gagal menulis log tidak boleh mengganggu apa pun.
 */
if ( ! function_exists('waktu_packer_fase'))
{
	/** Tandai satu fase di dalam request; tanpa argumen mengembalikan semua penanda. */
	function waktu_packer_fase($nama = NULL)
	{
		static $fase = array();

		if ($nama === NULL)
		{
			return $fase;
		}

		if (iresis_secret('waktu_packer_aktif', FALSE))
		{
			$awal = isset($_SERVER['REQUEST_TIME_FLOAT']) ? (float) $_SERVER['REQUEST_TIME_FLOAT'] : microtime(TRUE);
			$fase[$nama] = round((microtime(TRUE) - $awal) * 1000, 1);
		}
	}
}

if ( ! function_exists('waktu_packer_pasang'))
{
	/**
	 * Pasang pencatat untuk request ini. $ci = controller; $metode_dicatat = daftar nama method yang dicatat.
	 */
	function waktu_packer_pasang($ci, array $metode_dicatat)
	{
		if ( ! iresis_secret('waktu_packer_aktif', FALSE))
		{
			return;
		}

		$metode = $ci->router->method;
		if ( ! in_array($metode, $metode_dicatat, TRUE))
		{
			return;
		}

		$awal = isset($_SERVER['REQUEST_TIME_FLOAT']) ? (float) $_SERVER['REQUEST_TIME_FLOAT'] : microtime(TRUE);
		$boot = (microtime(TRUE) - $awal) * 1000;
		$pc   = (isset($ci->data) && isset($ci->data['nama_pk'])) ? $ci->data['nama_pk'] : '-';

		register_shutdown_function(function () use ($awal, $boot, $pc, $metode, $ci) {
			$q    = (isset($ci->db) && isset($ci->db->query_count)) ? (int) $ci->db->query_count : 0;
			$fase = waktu_packer_fase();

			@file_put_contents(
				APPPATH . 'logs/waktu_packer.log',
				date('Y-m-d H:i:s') . ' ' . $pc . ' ' . $metode
					. ' total_ms=' . round((microtime(TRUE) - $awal) * 1000, 1)
					. ' boot_ms=' . round($boot, 1)
					. ' mem_mb=' . round(memory_get_peak_usage(TRUE) / 1048576, 1)
					. ' query=' . $q
					. ' http=' . http_response_code()
					. ($fase ? ' fase=' . implode(',', array_map(function ($k, $v) { return $k . ':' . $v; }, array_keys($fase), $fase)) : '')
					. PHP_EOL,
				FILE_APPEND | LOCK_EX
			);
		});
	}
}
