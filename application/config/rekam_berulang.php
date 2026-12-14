<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/*
 | Resi yang boleh direkam berkali-kali di Scan Resi Packer (Webcam) -- pesanan
 | sangat besar yang tidak selesai sekali packing.
 |
 | Untuk resi di daftar ini: scan 1 mulai rekam, scan 2 berhenti (resi BELUM
 | dianggap di-packing), scan 3 rekaman baru, scan 4 berhenti, dan seterusnya.
 | Resi baru tercatat selesai di-packing lewat tombol Submit saat rekaman berjalan.
 */
$config['resi_rekam_berulang'] = ['009939251']; // SO-009939251, 10.000 pcs (14 Des 2026)

// Pengganti Video_unggah::MAKS_BAGIAN_VIDEO untuk resi di daftar atas (satu koli satu rekaman pun muat).
$config['maks_bagian_rekam_berulang'] = 150;

// Rekaman resi di daftar atas dipotong otomatis tiap sekian detik (tanpa scan), supaya
// berkasnya tidak besar. Batas total 90 menit per scan mulai tetap berlaku. 0 = mati.
$config['potong_detik_rekam_berulang'] = 900;
