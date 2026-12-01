<?php

namespace Database\Seeders\Posyandu;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class JenisPemeriksaanSeeder extends Seeder
{
    public function run(): void
    {
        $db = DB::connection('posyandu');

        $pos = $db->table('pos_pemeriksaan')
            ->pluck('id', 'kode');

        $kelompok = $db->table('kelompok_sasaran')
            ->pluck('id', 'kode');

        $semuaKelompok = [
            'BAYI',
            'BALITA',
            'PRASEKOLAH',
            'SEKOLAH',
            'REMAJA',
            'DEWASA',
            'LANSIA',
        ];

        $kelompokDewasa = ['DEWASA', 'LANSIA'];

        $data = [
            // POS-02: Berat Badan dan Tinggi Badan
            [
                'kode' => 'BB',
                'nama' => 'Berat Badan',
                'pos' => 'POS-02',
                'satuan' => 'kg',
                'tipe_nilai' => 'numeric',
                'kelompok' => $semuaKelompok,
                'wajib' => true,
            ],
            [
                'kode' => 'TB',
                'nama' => 'Tinggi / Panjang Badan',
                'pos' => 'POS-02',
                'satuan' => 'cm',
                'tipe_nilai' => 'numeric',
                'kelompok' => $semuaKelompok,
                'wajib' => false,
            ],

            // POS-03: Tensi dan Lingkar Pinggang
            [
                'kode' => 'TDS',
                'nama' => 'Tekanan Darah Sistolik',
                'pos' => 'POS-03',
                'satuan' => 'mmHg',
                'tipe_nilai' => 'numeric',
                'kelompok' => $kelompokDewasa,
                'wajib' => true,
            ],
            [
                'kode' => 'TDD',
                'nama' => 'Tekanan Darah Diastolik',
                'pos' => 'POS-03',
                'satuan' => 'mmHg',
                'tipe_nilai' => 'numeric',
                'kelompok' => $kelompokDewasa,
                'wajib' => true,
            ],
            [
                'kode' => 'LINGKAR_PINGGANG',
                'nama' => 'Lingkar Pinggang',
                'pos' => 'POS-03',
                'satuan' => 'cm',
                'tipe_nilai' => 'numeric',
                'kelompok' => $kelompokDewasa,
                'wajib' => true,
            ],

            // POS-04: Pencatatan dan Keluhan - Faktor Risiko
            [
                'kode' => 'MEROKOK',
                'nama' => 'Merokok',
                'pos' => 'POS-04',
                'satuan' => null,
                'tipe_nilai' => 'boolean',
                'kelompok' => $kelompokDewasa,
                'wajib' => true,
            ],
            [
                'kode' => 'KURANG_AKTIFITAS_FISIK',
                'nama' => 'Kurang Aktivitas Fisik',
                'pos' => 'POS-04',
                'satuan' => null,
                'tipe_nilai' => 'boolean',
                'kelompok' => $kelompokDewasa,
                'wajib' => true,
            ],
            [
                'kode' => 'POLA_MAKAN',
                'nama' => 'Pola Makan Tidak Sehat',
                'pos' => 'POS-04',
                'satuan' => null,
                'tipe_nilai' => 'boolean',
                'kelompok' => $kelompokDewasa,
                'wajib' => true,
            ],
            [
                'kode' => 'KONSUMSI_ALKOHOL',
                'nama' => 'Konsumsi Alkohol',
                'pos' => 'POS-04',
                'satuan' => null,
                'tipe_nilai' => 'boolean',
                'kelompok' => $kelompokDewasa,
                'wajib' => true,
            ],
            [
                'kode' => 'GULA_BERLEBIHAN',
                'nama' => 'Konsumsi Gula Berlebihan',
                'pos' => 'POS-04',
                'satuan' => null,
                'tipe_nilai' => 'boolean',
                'kelompok' => $kelompokDewasa,
                'wajib' => true,
            ],
            [
                'kode' => 'GARAM_BERLEBIHAN',
                'nama' => 'Konsumsi Garam Berlebihan',
                'pos' => 'POS-04',
                'satuan' => null,
                'tipe_nilai' => 'boolean',
                'kelompok' => $kelompokDewasa,
                'wajib' => true,
            ],
            [
                'kode' => 'LEMAK_BERLEBIHAN',
                'nama' => 'Konsumsi Lemak Berlebihan',
                'pos' => 'POS-04',
                'satuan' => null,
                'tipe_nilai' => 'boolean',
                'kelompok' => $kelompokDewasa,
                'wajib' => true,
            ],
            [
                'kode' => 'KURANG_MAKAN_BUAH_SAYUR',
                'nama' => 'Kurang Makan Buah dan Sayur',
                'pos' => 'POS-04',
                'satuan' => null,
                'tipe_nilai' => 'boolean',
                'kelompok' => $kelompokDewasa,
                'wajib' => true,
            ],

            // POS-05: Pemeriksaan Laboratorium
            [
                'kode' => 'GULA_DARAH',
                'nama' => 'Gula Darah',
                'pos' => 'POS-05',
                'satuan' => 'mg/dL',
                'tipe_nilai' => 'numeric',
                'kelompok' => $kelompokDewasa,
                'wajib' => false,
            ],
            [
                'kode' => 'KOLESTEROL',
                'nama' => 'Kolesterol',
                'pos' => 'POS-05',
                'satuan' => 'mg/dL',
                'tipe_nilai' => 'numeric',
                'kelompok' => $kelompokDewasa,
                'wajib' => false,
            ],
            [
                'kode' => 'ASAM_URAT',
                'nama' => 'Asam Urat',
                'pos' => 'POS-05',
                'satuan' => 'mg/dL',
                'tipe_nilai' => 'numeric',
                'kelompok' => $kelompokDewasa,
                'wajib' => false,
            ],
        ];

        foreach ($data as $item) {
            $posId = $pos[$item['pos']] ?? null;

            if (!$posId) {
                throw new \RuntimeException(
                    "Pos pemeriksaan {$item['pos']} belum tersedia."
                );
            }

            $db->table('jenis_pemeriksaan')->updateOrInsert(
                ['kode' => $item['kode']],
                [
                    'pos_pemeriksaan_id' => $posId,
                    'nama' => $item['nama'],
                    'satuan' => $item['satuan'],
                    'tipe_nilai' => $item['tipe_nilai'],
                    'keterangan' => null,
                    'wajib' => $item['wajib'],
                    'status' => true,
                    'updated_at' => now(),
                    'created_at' => now(),
                ]
            );

            $jenisId = $db->table('jenis_pemeriksaan')
                ->where('kode', $item['kode'])
                ->value('id');

            foreach ($item['kelompok'] as $kodeKelompok) {
                $kelompokId = $kelompok[$kodeKelompok] ?? null;

                if (!$kelompokId) {
                    throw new \RuntimeException(
                        "Kelompok sasaran {$kodeKelompok} belum tersedia."
                    );
                }

                $db->table('jenis_pemeriksaan_kelompok')->updateOrInsert(
                    [
                        'jenis_pemeriksaan_id' => $jenisId,
                        'kelompok_sasaran_id' => $kelompokId,
                    ],
                    [
                        'updated_at' => now(),
                        'created_at' => now(),
                    ]
                );
            }
        }
    }
}
