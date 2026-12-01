<?php

namespace App\Modules\Posyandu\Services;

use App\Modules\Posyandu\Models\KunjunganPos;
use App\Modules\Posyandu\Models\JenisPemeriksaan;
use App\Modules\Posyandu\Models\Pemeriksaan;
use App\Modules\Posyandu\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PemeriksaanService
{
    public function __construct(
        protected PetugasContextService $petugasContext
    ) {}

    /**
     * Menyimpan beberapa hasil pemeriksaan sekaligus.
     */
    public function simpan(
        int $kunjunganPosId,
        array $data,
        int $userId
    ): KunjunganPos {
        return DB::connection('posyandu')->transaction(function () use (
            $kunjunganPosId,
            $data,
            $userId
        ) {
            $kunjunganPos = KunjunganPos::query()
                ->with([
                    'kunjungan.kegiatan',
                    'posyanduPos.posPemeriksaan',
                ])
                ->whereKey($kunjunganPosId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($kunjunganPos->status !== 'in_progress') {
                throw ValidationException::withMessages([
                    'kunjungan_pos_id' => 'Pemeriksaan hanya dapat dilakukan ketika antrean sedang berlangsung.',
                ]);
            }

            $posyanduPos = $kunjunganPos->posyanduPos;

            if (!$posyanduPos || !$posyanduPos->status) {
                throw ValidationException::withMessages([
                    'posyandu_pos_id' => 'Pos pemeriksaan tidak ditemukan atau tidak aktif.',
                ]);
            }

            $user = User::query()->findOrFail($userId);

            $petugasPosyanduId = $this->cariPetugas(
                $user,
                $kunjunganPos,
                true
            );

            // Validasi kombinasi jenis pemeriksaan dan nomor pengukuran.
            $kombinasi = collect($data)->map(function ($item) {
                $jenisId = $item['jenis_pemeriksaan_id'] ?? '';
                $pengukuranKe = $item['pengukuran_ke'] ?? 1;

                return $jenisId . '-' . $pengukuranKe;
            });

            if ($kombinasi->unique()->count() !== $kombinasi->count()) {
                throw ValidationException::withMessages([
                    'pemeriksaan' => 'Jenis pemeriksaan dan nomor pengukuran tidak boleh duplikat.',
                ]);
            }

            // validasi BB
            $isPos02 = $posyanduPos->posPemeriksaan?->kode === 'POS-02';

            if ($isPos02) {
                $jenisBB = JenisPemeriksaan::query()
                    ->where('pos_pemeriksaan_id', $posyanduPos->pos_pemeriksaan_id)
                    ->where('kode', 'BB')
                    ->where('status', true)
                    ->first();

                if (!$jenisBB) {
                    throw ValidationException::withMessages([
                        'pemeriksaan' => 'Konfigurasi pemeriksaan berat badan tidak ditemukan.',
                    ]);
                }

                $itemBB = collect($data)->first(
                    fn($item) =>
                    (int) ($item['jenis_pemeriksaan_id'] ?? 0) ===
                        (int) $jenisBB->id
                );

                $nilaiBB = $itemBB['nilai_numerik'] ?? null;

                if (
                    $nilaiBB === null ||
                    $nilaiBB === '' ||
                    !is_numeric($nilaiBB) ||
                    (float) $nilaiBB <= 0
                ) {
                    throw ValidationException::withMessages([
                        'pemeriksaan' => 'Berat badan wajib diisi dan harus lebih dari 0.',
                    ]);
                }
            }

            foreach ($data as $item) {
                $jenisId = $item['jenis_pemeriksaan_id'] ?? null;

                if (!$jenisId) {
                    throw ValidationException::withMessages([
                        'pemeriksaan' => 'Jenis pemeriksaan harus dipilih.',
                    ]);
                }

                $jenis = JenisPemeriksaan::query()
                    ->whereKey($jenisId)
                    ->where(
                        'pos_pemeriksaan_id',
                        $posyanduPos->pos_pemeriksaan_id
                    )
                    ->where('status', true)
                    ->first();

                if (!$jenis) {
                    throw ValidationException::withMessages([
                        'pemeriksaan' => 'Jenis pemeriksaan tidak valid atau bukan bagian dari pos ini.',
                    ]);
                }

                // Semua kolom nilai diawali null.
                $nilaiNumerik = null;
                $nilaiTeks = null;
                $nilaiBoolean = null;

                switch ($jenis->tipe_nilai) {
                    case 'numeric':
                        $nilai = $item['nilai_numerik'] ?? null;

                        // TB pada POS-02 boleh kosong atau null.
                        if (
                            $isPos02 &&
                            strtoupper($jenis->kode) === 'TB' &&
                            ($nilai === null || $nilai === '')
                        ) {
                            $nilaiNumerik = null;
                            break;
                        }

                        if (
                            $nilai === null ||
                            $nilai === '' ||
                            !is_numeric($nilai)
                        ) {
                            throw ValidationException::withMessages([
                                'pemeriksaan' => "Nilai {$jenis->nama} harus berupa angka yang valid.",
                            ]);
                        }

                        // BB tidak boleh nol atau negatif.
                        if (
                            $isPos02 &&
                            strtoupper($jenis->kode) === 'BB' &&
                            (float) $nilai <= 0
                        ) {
                            throw ValidationException::withMessages([
                                'pemeriksaan' => 'Berat badan harus lebih dari 0.',
                            ]);
                        }

                        // TB tidak boleh negatif.
                        if (
                            $isPos02 &&
                            strtoupper($jenis->kode) === 'TB' &&
                            (float) $nilai < 0
                        ) {
                            throw ValidationException::withMessages([
                                'pemeriksaan' => 'Tinggi badan tidak boleh negatif.',
                            ]);
                        }

                        $nilaiNumerik = $nilai;
                        break;

                    case 'text':
                        $nilai = $item['nilai_teks'] ?? null;

                        if (blank($nilai)) {
                            throw ValidationException::withMessages([
                                'pemeriksaan' => "Nilai {$jenis->nama} wajib diisi.",
                            ]);
                        }

                        $nilaiTeks = $nilai;
                        break;

                    case 'boolean':
                        $nilai = $item['nilai_boolean'] ?? null;

                        if (
                            $nilai === null ||
                            !in_array($nilai, [
                                true,
                                false,
                                0,
                                1,
                                '0',
                                '1',
                            ], true)
                        ) {
                            throw ValidationException::withMessages([
                                'pemeriksaan' => "Nilai {$jenis->nama} harus berupa Ya atau Tidak.",
                            ]);
                        }

                        $nilaiBoolean = filter_var(
                            $nilai,
                            FILTER_VALIDATE_BOOLEAN
                        );
                        break;

                    default:
                        throw ValidationException::withMessages([
                            'pemeriksaan' => "Tipe nilai {$jenis->nama} belum didukung.",
                        ]);
                }

                Pemeriksaan::updateOrCreate(
                    [
                        'kunjungan_pos_id' => $kunjunganPos->id,
                        'jenis_pemeriksaan_id' => $jenis->id,
                        'pengukuran_ke' => $item['pengukuran_ke'] ?? 1,
                    ],
                    [
                        'nilai_numerik' => $nilaiNumerik,
                        'nilai_teks' => $nilaiTeks,
                        'nilai_boolean' => $nilaiBoolean,
                        'keterangan' => $item['keterangan'] ?? null,
                        'petugas_posyandu_id' => $petugasPosyanduId,
                        'waktu_pemeriksaan' => now(),
                    ]
                );
            }

            // POS-02 otomatis selesai setelah BB dan TB berhasil disimpan.
            if ($isPos02) {
                $waktuSelesai = now();

                $kunjunganPos->update([
                    'status' => 'completed',
                    'waktu_selesai' => $waktuSelesai,
                ]);

                // Periksa apakah seluruh POS dalam kunjungan sudah selesai.
                $masihAdaAntrean = KunjunganPos::query()
                    ->where('kunjungan_id', $kunjunganPos->kunjungan_id)
                    ->where('status', '!=', 'completed')
                    ->exists();

                if (!$masihAdaAntrean) {
                    $kunjunganPos->kunjungan->update([
                        'status' => 'selesai',
                    ]);
                }
            }
            
            return $kunjunganPos->fresh([
                'kunjungan.warga',
                'posyanduPos.posPemeriksaan',
                'pemeriksaan.jenisPemeriksaan',
            ]);
        });
    }

    /**
     * Mengambil detail pemeriksaan per kunjungan pos.
     */
    public function detail(int $kunjunganPosId, int $userId): array
    {
        $kunjunganPos = KunjunganPos::query()
            ->with([
                'kunjungan.warga',
                'kunjungan.kegiatan',
                'posyanduPos.posPemeriksaan',
                'pemeriksaan',
            ])
            ->findOrFail($kunjunganPosId);

        $posyanduPos = $kunjunganPos->posyanduPos;

        if (!$posyanduPos || !$posyanduPos->status) {
            throw ValidationException::withMessages([
                'posyandu_pos_id' => 'Konfigurasi pos pemeriksaan tidak ditemukan atau tidak aktif.',
            ]);
        }

        $user = User::query()->findOrFail($userId);

        // Validasi hak akses Admin atau Kader.
        $this->cariPetugas($user, $kunjunganPos);

        $jenisPemeriksaan = JenisPemeriksaan::query()
            ->where(
                'pos_pemeriksaan_id',
                $posyanduPos->pos_pemeriksaan_id
            )
            ->where('status', true)
            ->orderBy('id')
            ->get();

        $hasilPemeriksaan = $kunjunganPos->pemeriksaan
            ->sortBy('pengukuran_ke')
            ->groupBy('jenis_pemeriksaan_id');

        $posPemeriksaan = $posyanduPos->posPemeriksaan;

        return [
            'kunjungan_pos' => [
                'id' => $kunjunganPos->id,
                'status' => $kunjunganPos->status,
                'catatan' => $kunjunganPos->catatan,
                'waktu_mulai' => $kunjunganPos->waktu_mulai,
                'waktu_selesai' => $kunjunganPos->waktu_selesai,
            ],

            'kunjungan' => [
                'id' => $kunjunganPos->kunjungan->id,
                'nomor_antrian' => $kunjunganPos->kunjungan->nomor_antrian,
                'warga' => [
                    'id' => $kunjunganPos->kunjungan->warga->id,
                    'nama' => $kunjunganPos->kunjungan->warga->nama,
                    'jenis_kelamin' => $kunjunganPos->kunjungan->warga->jenis_kelamin,
                    'tanggal_lahir' => $kunjunganPos->kunjungan->warga->tanggal_lahir,
                ],
            ],

            'pos_pemeriksaan' => [
                'id' => $posPemeriksaan->id,
                'posyandu_pos_id' => $posyanduPos->id,
                'kode' => $posPemeriksaan->kode,
                'nama' => $posPemeriksaan->nama,
                'urutan' => $posyanduPos->urutan,
            ],

            'jenis_pemeriksaan' => $jenisPemeriksaan
                ->map(function ($jenis) use ($hasilPemeriksaan) {
                    $hasil = $hasilPemeriksaan->get(
                        $jenis->id,
                        collect()
                    );

                    return [
                        'id' => $jenis->id,
                        'kode' => $jenis->kode,
                        'nama' => $jenis->nama,
                        'satuan' => $jenis->satuan,
                        'tipe_nilai' => $jenis->tipe_nilai,
                        'wajib' => $jenis->wajib,
                        'keterangan' => $jenis->keterangan,

                        'hasil' => $hasil->map(function ($item) {
                            return [
                                'id' => $item->id,
                                'pengukuran_ke' => $item->pengukuran_ke,
                                'nilai_numerik' => $item->nilai_numerik,
                                'nilai_teks' => $item->nilai_teks,
                                'nilai_boolean' => $item->nilai_boolean,
                                'keterangan' => $item->keterangan,
                                'waktu_pemeriksaan' => $item->waktu_pemeriksaan,
                            ];
                        })->values(),
                    ];
                })
                ->values(),
        ];
    }

    /**
     * Memastikan petugas memiliki akses ke POS kunjungan
     * dan merupakan petugas yang menangani antrean.
     */
    private function cariPetugas(
        User $user,
        KunjunganPos $kunjunganPos,
        bool $wajibPemilik = false
    ): int {
        $kegiatan = $kunjunganPos->kunjungan?->kegiatan;
        $posyanduPos = $kunjunganPos->posyanduPos;

        if (!$kegiatan || !$posyanduPos) {
            throw ValidationException::withMessages([
                'kunjungan_pos' => 'Data kunjungan atau konfigurasi pos tidak valid.',
            ]);
        }

        if (
            (int) $kegiatan->posyandu_id !==
            (int) $posyanduPos->posyandu_id
        ) {
            throw ValidationException::withMessages([
                'kunjungan_pos' => 'Pos pemeriksaan tidak sesuai dengan Posyandu kegiatan.',
            ]);
        }

        // Validasi akses petugas terhadap POS.
        $assignment = $this->petugasContext->authorizePosPemeriksaan(
            $user,
            (int) $kegiatan->posyandu_id,
            (int) $posyanduPos->id
        );

        // Admin boleh mengakses seluruh antrean di Posyandunya.
        if ($assignment->peran === 'admin') {
            return (int) $assignment->id;
        }

        $petugasPemilikId = $kunjunganPos->petugas_posyandu_id;

        // Pemeriksaan yang sedang berlangsung wajib memiliki petugas.
        if ($wajibPemilik && !$petugasPemilikId) {
            throw ValidationException::withMessages([
                'petugas_posyandu_id' => 'Antrean belum memiliki petugas yang menangani.',
            ]);
        }

        // Kader hanya boleh mengakses antrean miliknya.
        if (
            $petugasPemilikId !== null &&
            (int) $petugasPemilikId !== (int) $assignment->id
        ) {
            throw new AuthorizationException(
                'Anda tidak berwenang mengakses pemeriksaan yang ditangani petugas lain.'
            );
        }

        return (int) $assignment->id;
    }
}
