<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * Diagnosa scan resi picker yang lambat.
 *
 * Tiap scan yang waktu servernya di atas AMBANG ditulis satu baris JSON ke
 * application/logs/scan_picker_lambat.log: penyebab, lama tiap tahap, query
 * terlama, dan query lain yang sedang jalan di database saat itu.
 * Ringkasannya: python tests/optimasi/ringkas_scan_picker.py
 *
 * Matikan lewat 'diagnosa_scan_picker' => FALSE di secrets.php.
 * Gagal mendiagnosa atau menulis log tidak boleh mengganggu scan.
 */
if ( ! defined('DIAG_SCAN_AMBANG_MS'))
{
	define('DIAG_SCAN_AMBANG_MS', 100);
}

if ( ! function_exists('diag_fase'))
{
	/** Tandai akhir satu tahap (ms sejak request diterima). Tanpa argumen mengembalikan semua penanda. */
	function diag_fase($nama = NULL)
	{
		static $fase = array();

		if ($nama !== NULL)
		{
			$fase[$nama] = diag_umur_ms();
		}

		return $fase;
	}

	function diag_umur_ms()
	{
		$awal = isset($_SERVER['REQUEST_TIME_FLOAT']) ? (float) $_SERVER['REQUEST_TIME_FLOAT'] : microtime(TRUE);

		return round((microtime(TRUE) - $awal) * 1000, 1);
	}
}

if ( ! function_exists('diag_scan_penyebab'))
{
	/**
	 * Tentukan penyebab dari lama tiap tahap.
	 *
	 * @param array $tahap   nama tahap => lama ms
	 * @param array $queries daftar ['ms' => float, 'sql' => string, 'tahap' => string]
	 * @return array ['kode' => string, 'penyebab' => string]
	 */
	function diag_scan_penyebab(array $tahap, array $queries, $total)
	{
		if ( ! $tahap)
		{
			return array('kode' => 'TIDAK_DIKETAHUI', 'penyebab' => 'Tidak ada data tahap');
		}

		arsort($tahap);
		$nama = key($tahap);
		$lama = current($tahap);

		// Tidak ada tahap yang dominan: semuanya ikut melambat.
		if ($lama < $total * 0.4)
		{
			return array('kode' => 'SERVER_SIBUK', 'penyebab' => 'Melambat merata di banyak tahap (CPU atau disk server sedang sibuk)');
		}

		$tetap = array(
			'masuk'       => array('ANTRE_APACHE', 'Request lama sebelum sampai ke aplikasi (antrean Apache atau PHP memuat berkas)'),
			'sesi'        => array('SESI_KONEKSI', 'Lama membuka sesi dan koneksi database (request lain dari login yang sama belum selesai, atau database lambat menerima koneksi)'),
			'konstruktor' => array('PERSIAPAN', 'Lama di persiapan aplikasi (menu, hak akses, atau migrasi)'),
			'commit'      => array('COMMIT_DISK', 'Lama menyimpan permanen ke database (disk sedang sibuk)'),
		);
		if (isset($tetap[$nama]))
		{
			return array('kode' => $tetap[$nama][0], 'penyebab' => $tetap[$nama][1]);
		}

		$terberat = NULL;
		foreach ($queries as $q)
		{
			if ($q['tahap'] === $nama && ($terberat === NULL || $q['ms'] > $terberat['ms']))
			{
				$terberat = $q;
			}
		}

		if ($terberat !== NULL && $terberat['ms'] >= $lama * 0.5)
		{
			$tulis = preg_match('/^\s*(insert|update|delete|replace)/i', $terberat['sql']);

			return array(
				'kode'     => $tulis ? 'QUERY_TULIS' : 'QUERY_BACA',
				'penyebab' => ($tulis ? 'Query simpan lambat (menunggu kunci baris atau disk)' : 'Query baca lambat (index, data tidak ada di memori, atau database sibuk)')
					. ' pada tahap ' . $nama,
			);
		}

		return array('kode' => 'PHP_CPU', 'penyebab' => 'Lama di luar query pada tahap ' . $nama . ' (CPU server sibuk atau tulis berkas lambat)');
	}
}

if ( ! function_exists('diag_scan_mulai'))
{
	/** Daftarkan pencatat; dipanggil sekali di awal request scan. */
	function diag_scan_mulai($ci_getter)
	{
		if ( ! iresis_secret('diagnosa_scan_picker', TRUE))
		{
			return;
		}

		diag_fase('masuk');

		register_shutdown_function(function () use ($ci_getter) {
			try
			{
				diag_fase('respons');
				$total = diag_umur_ms();
				if ($total <= DIAG_SCAN_AMBANG_MS)
				{
					return;
				}

				diag_scan_tulis($ci_getter(), diag_fase(), $total);
			}
			catch (\Throwable $e)
			{
				// Diagnosa tidak boleh merusak respons scan.
			}
		});
	}

	function diag_scan_tulis($ci, array $fase, $total)
	{
		// Penanda kumulatif -> lama per tahap.
		$tahap = array();
		$sebelum = 0;
		foreach ($fase as $nama => $ms)
		{
			$tahap[$nama] = round($ms - $sebelum, 1);
			$sebelum = $ms;
		}

		$db = ($ci && isset($ci->db)) ? $ci->db : NULL;
		$queries = array();
		if ($db && ! empty($db->queries))
		{
			// Urutan query dipetakan ke tahap lewat jumlah query saat penanda dibuat.
			$batas = diag_query_batas();
			foreach ($db->queries as $i => $sql)
			{
				$nama_tahap = 'respons';
				foreach ($batas as $nama => $jumlah)
				{
					if ($i < $jumlah)
					{
						$nama_tahap = $nama;
						break;
					}
				}
				$queries[] = array(
					'ms'    => round($db->query_times[$i] * 1000, 1),
					'tahap' => $nama_tahap,
					'sql'   => substr(preg_replace('/\s+/', ' ', $sql), 0, 250),
				);
			}
		}

		$sebab = diag_scan_penyebab($tahap, $queries, $total);

		usort($queries, function ($a, $b) {
			return $b['ms'] <=> $a['ms'];
		});

		// Query aplikasi lain yang masih jalan (diambil sesudah scan selesai).
		$lain = array();
		if ($db && $db->conn_id)
		{
			$db->save_queries = FALSE;
			$debug = $db->db_debug;
			$db->db_debug = FALSE;
			$hasil = $db->query("SELECT time, state, LEFT(info, 200) AS info FROM information_schema.processlist
				WHERE command <> 'Sleep' AND id <> CONNECTION_ID() ORDER BY time DESC LIMIT 5");
			if ($hasil)
			{
				$lain = $hasil->result_array();
			}
			$db->db_debug = $debug;
		}

		$baris = array(
			'waktu'       => date('Y-m-d H:i:s'),
			'pc'          => ($ci && isset($ci->session)) ? $ci->session->userdata('nama_pk') : NULL,
			'noresi'      => isset($_POST['noresi']) ? substr((string) $_POST['noresi'], 0, 50) : NULL,
			'total_ms'    => $total,
			'kode'        => $sebab['kode'],
			'penyebab'    => $sebab['penyebab'],
			'tahap_ms'    => $tahap,
			'query_top'   => array_slice($queries, 0, 3),
			'query_lain'  => $lain,
			'http'        => http_response_code(),
		);

		@file_put_contents(
			APPPATH . 'logs/scan_picker_lambat.log',
			json_encode($baris, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR) . PHP_EOL,
			FILE_APPEND | LOCK_EX
		);
	}

	/** Jumlah query yang sudah jalan saat tiap tahap ditutup. */
	function diag_query_batas($nama = NULL, $jumlah = NULL)
	{
		static $batas = array();

		if ($nama !== NULL)
		{
			$batas[$nama] = $jumlah;
		}

		return $batas;
	}
}

if ( ! function_exists('diag_tahap'))
{
	/** Tutup satu tahap sekaligus catat posisi query-nya. */
	function diag_tahap($nama, $db = NULL)
	{
		diag_fase($nama);
		diag_query_batas($nama, ($db && ! empty($db->queries)) ? count($db->queries) : 0);
	}
}
