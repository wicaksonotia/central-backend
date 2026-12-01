<?php

namespace App\Modules\Posyandu\Services;

use App\Modules\Posyandu\Models\User;
use App\Modules\Posyandu\Models\KegiatanPosyandu;
use App\Modules\Posyandu\Models\Kunjungan;
use App\Modules\Posyandu\Models\PosyanduPos;
use App\Modules\Posyandu\Models\KunjunganPos;
use App\Modules\Posyandu\Models\Pemeriksaan;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AntrianService
{
    public function __construct(
        protected PetugasContextService $petugasContext
    ) {}

    /**
     * Menampilkan antrean berdasarkan kegiatan dan pos.
     */
    public function daftar(
        User $user,
        int $kegiatanId,
        int $posyanduPosId
    ) {
        $this->validasiAkses(
            $user,
            $kegiatanId,
            $posyanduPosId
        );

        return KunjunganPos::query()
            ->with([
                'kunjungan.warga',
                'posyanduPos.posPemeriksaan',
            ])
            ->where('posyandu_pos_id', $posyanduPosId)
            ->whereHas('kunjungan', function ($query) use ($kegiatanId) {
                $query->where('kegiatan_id', $kegiatanId);
            })
            ->orderByRaw("
                CASE status
                    WHEN 'in_progress' THEN 1
                    WHEN 'waiting' THEN 2
                    WHEN 'skipped' THEN 3
                    WHEN 'completed' THEN 4
                    ELSE 5
                END
            ")
            ->orderBy('urutan_panggil')
            ->orderBy('id')
            ->get();
    }

    /**
     * Memanggil warga.
     */

    public function panggil(
        User $user,
        int $kegiatanId,
        int $posyanduPosId,
        int $kunjunganPosId
    ): KunjunganPos {
        return DB::connection('posyandu')->transaction(function () use (
            $user,
            $kegiatanId,
            $posyanduPosId,
            $kunjunganPosId
        ) {
            $this->validasiAkses(
                $user,
                $kegiatanId,
                $posyanduPosId
            );

            $pos = PosyanduPos::query()
                ->whereKey($posyanduPosId)
                ->lockForUpdate()
                ->firstOrFail();

            if (!$pos->status) {
                throw ValidationException::withMessages([
                    'posyandu_pos_id' => 'Pos pemeriksaan sudah tidak aktif.',
                ]);
            }

            // Ambil penugasan petugas berdasarkan user login
            // sekaligus validasi hak akses terhadap POS.
            $petugas = $this->petugasContext->authorizePosPemeriksaan(
                $user,
                (int) $pos->posyandu_id,
                $posyanduPosId
            );

            $antrian = $this->ambilAntrian(
                $kegiatanId,
                $posyanduPosId,
                $kunjunganPosId,
                true
            );

            if ($antrian->status !== 'waiting') {
                throw ValidationException::withMessages([
                    'antrian' => 'Hanya antrean yang sedang menunggu yang dapat dipanggil.',
                ]);
            }

            $urutanBerikutnya = (int) KunjunganPos::query()
                ->where('posyandu_pos_id', $posyanduPosId)
                ->whereHas('kunjungan', function ($query) use ($kegiatanId) {
                    $query->where('kegiatan_id', $kegiatanId);
                })
                ->max('urutan_panggil') + 1;

            $antrian->update([
                'petugas_posyandu_id' => $petugas->id,
                'status' => 'in_progress',
                'urutan_panggil' => $urutanBerikutnya,
                'waktu_mulai' => now(),
            ]);

            return $antrian->fresh([
                'kunjungan.warga',
                'posyanduPos.posPemeriksaan',
            ]);
        });
    }

    /**
     * Melewati antrean.
     */
    public function lewati(
        User $user,
        int $kegiatanId,
        int $posyanduPosId,
        int $kunjunganPosId
    ): KunjunganPos {
        return DB::connection('posyandu')->transaction(function () use (
            $user,
            $kegiatanId,
            $posyanduPosId,
            $kunjunganPosId
        ) {
            $this->validasiAkses(
                $user,
                $kegiatanId,
                $posyanduPosId
            );

            $antrian = $this->ambilAntrian(
                $kegiatanId,
                $posyanduPosId,
                $kunjunganPosId,
                true
            );

            if (!in_array($antrian->status, ['waiting', 'in_progress'])) {
                throw ValidationException::withMessages([
                    'antrian' => 'Antrean ini tidak dapat dilewati.',
                ]);
            }

            // Jika antrean sedang dikerjakan, hanya petugas pemilik
            // antrean atau admin yang boleh melewatinya.
            if ($antrian->status === 'in_progress') {
                $pos = PosyanduPos::query()
                    ->findOrFail($posyanduPosId);

                $this->validasiPemilikAntrian(
                    $user,
                    $pos,
                    $antrian
                );
            }

            $antrian->update([
                'status' => 'skipped',
            ]);

            return $antrian->fresh([
                'kunjungan.warga',
                'posyanduPos.posPemeriksaan',
            ]);
        });
    }

    /**
     * Memasukkan kembali antrean yang dilewati.
     */
    public function panggilUlang(
        User $user,
        int $kegiatanId,
        int $posyanduPosId,
        int $kunjunganPosId
    ): KunjunganPos {
        return DB::connection('posyandu')->transaction(function () use (
            $user,
            $kegiatanId,
            $posyanduPosId,
            $kunjunganPosId
        ) {
            $this->validasiAkses(
                $user,
                $kegiatanId,
                $posyanduPosId
            );

            $antrian = $this->ambilAntrian(
                $kegiatanId,
                $posyanduPosId,
                $kunjunganPosId,
                true
            );

            if ($antrian->status !== 'skipped') {
                throw ValidationException::withMessages([
                    'antrian' => 'Hanya antrean yang dilewati yang dapat dimasukkan kembali.',
                ]);
            }

            $antrian->update([
                'petugas_posyandu_id' => null,
                'status' => 'waiting',
                'urutan_panggil' => null,
                'waktu_mulai' => null,
                'waktu_selesai' => null,
            ]);

            return $antrian->fresh([
                'kunjungan.warga',
                'posyanduPos.posPemeriksaan',
            ]);
        });
    }

    /**
     * Menyelesaikan pemeriksaan di pos.
     */
    public function selesai(
        User $user,
        int $kegiatanId,
        int $posyanduPosId,
        int $kunjunganPosId
    ): KunjunganPos {
        return DB::connection('posyandu')->transaction(function () use (
            $user,
            $kegiatanId,
            $posyanduPosId,
            $kunjunganPosId
        ) {
            $posyanduPos = $this->validasiAkses(
                $user,
                $kegiatanId,
                $posyanduPosId
            );

            $kunjunganPos = $this->ambilAntrian(
                $kegiatanId,
                $posyanduPosId,
                $kunjunganPosId,
                true
            );

            if ($kunjunganPos->status !== 'in_progress') {
                throw ValidationException::withMessages([
                    'status' => 'Hanya pemeriksaan yang sedang berlangsung yang dapat diselesaikan.',
                ]);
            }

            // Pastikan antrean diselesaikan oleh petugas yang memanggilnya.
            $this->validasiPemilikAntrian(
                $user,
                $posyanduPos,
                $kunjunganPos
            );

            // Jenis pemeriksaan wajib berdasarkan konfigurasi Pos.
            $jenisWajib = $posyanduPos->jenisPemeriksaan()
                ->where('status', true)
                ->where('wajib', true)
                ->get();

            // Ambil seluruh hasil pemeriksaan.
            $hasil = Pemeriksaan::query()
                ->where('kunjungan_pos_id', $kunjunganPos->id)
                ->get()
                ->groupBy('jenis_pemeriksaan_id');

            $belumDiisi = [];

            foreach ($jenisWajib as $jenis) {
                $pengukuran = $hasil->get($jenis->id, collect());

                $sudahDiisi = $pengukuran->contains(
                    function ($item) use ($jenis) {
                        switch ($jenis->tipe_nilai) {
                            case 'numeric':
                                if ($jenis->kode === 'BB') {
                                    return $item->nilai_numerik !== null
                                        && is_numeric($item->nilai_numerik)
                                        && (float) $item->nilai_numerik > 0;
                                }

                                return $item->nilai_numerik !== null;

                            case 'text':
                                return filled($item->nilai_teks);

                            case 'boolean':
                                // false tetap dianggap sebagai hasil yang valid.
                                return $item->nilai_boolean !== null;

                            default:
                                return false;
                        }
                    }
                );

                if (!$sudahDiisi) {
                    $belumDiisi[] = $jenis->nama;
                }
            }

            if (count($belumDiisi) > 0) {
                throw ValidationException::withMessages([
                    'pemeriksaan' => [
                        'Pemeriksaan berikut belum diisi: '
                            . implode(', ', $belumDiisi),
                    ],
                ]);
            }

            $kunjunganPos->update([
                'status' => 'completed',
                'waktu_selesai' => now(),
            ]);

            // Periksa apakah seluruh POS pada kunjungan sudah selesai.
            $kunjungan = Kunjungan::query()
                ->whereKey($kunjunganPos->kunjungan_id)
                ->lockForUpdate()
                ->firstOrFail();

            $masihAdaAntrian = KunjunganPos::query()
                ->where('kunjungan_id', $kunjungan->id)
                ->where('status', '!=', 'completed')
                ->exists();

            // Jika seluruh POS selesai, selesaikan kunjungan.
            if (!$masihAdaAntrian && $kunjungan->status !== 'selesai') {
                $kunjungan->update([
                    'status' => 'selesai',
                ]);
            }

            return $kunjunganPos->fresh([
                'kunjungan.warga',
                'posyanduPos.posPemeriksaan',
                'pemeriksaan.jenisPemeriksaan',
            ]);
        });
    }

    /**
     * Memastikan antrean ditangani oleh petugas yang sedang login.
     *
     * Admin Posyandu boleh menangani semua antrean.
     * Kader hanya boleh menangani antrean miliknya sendiri.
     */
    private function validasiPemilikAntrian(
        User $user,
        PosyanduPos $posyanduPos,
        KunjunganPos $kunjunganPos
    ): void {
        $assignment = $this->petugasContext->petugasAssignment(
            $user,
            (int) $posyanduPos->posyandu_id
        );

        // Admin Posyandu boleh menangani semua antrean.
        if ($assignment->peran === 'admin') {
            return;
        }

        if (
            !$kunjunganPos->petugas_posyandu_id ||
            (int) $kunjunganPos->petugas_posyandu_id !==
            (int) $assignment->id
        ) {
            throw new AuthorizationException(
                'Anda tidak berwenang menangani antrean milik petugas lain.'
            );
        }
    }

    /**
     * Memastikan kegiatan, pos, dan petugas berada dalam satu lingkup akses.
     */
    private function validasiAkses(
        User $user,
        int $kegiatanId,
        int $posyanduPosId
    ): PosyanduPos {
        $posyanduId = $this->ambilPosyanduIdKegiatan($kegiatanId);

        $assignment = $this->petugasContext->petugasAssignment(
            $user,
            $posyanduId
        );

        $pos = PosyanduPos::query()
            ->whereKey($posyanduPosId)
            ->where('posyandu_id', $posyanduId)
            ->where('status', true)
            ->firstOrFail();

        // Admin boleh mengakses semua pos aktif di Posyandunya.
        if ($assignment->peran === 'admin') {
            return $pos;
        }

        // Kader hanya boleh mengakses pos yang ditugaskan.
        $this->petugasContext->authorizePosPemeriksaan(
            $user,
            $posyanduId,
            $posyanduPosId
        );

        return $pos;
    }

    /**
     * Memastikan kegiatan benar-benar ada dan mengambil Posyandu-nya.
     */
    private function ambilPosyanduIdKegiatan(int $kegiatanId): int
    {
        $kegiatan = KegiatanPosyandu::query()
            ->findOrFail($kegiatanId);

        return (int) $kegiatan->posyandu_id;
    }

    /**
     * Mengambil antrean berdasarkan kegiatan dan pos.
     */
    private function ambilAntrian(
        int $kegiatanId,
        int $posyanduPosId,
        int $kunjunganPosId,
        bool $lock = false
    ): KunjunganPos {
        $query = KunjunganPos::query()
            ->whereKey($kunjunganPosId)
            ->where('posyandu_pos_id', $posyanduPosId)
            ->whereHas('kunjungan', function ($query) use ($kegiatanId) {
                $query->where('kegiatan_id', $kegiatanId);
            });

        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->firstOrFail();
    }
}
