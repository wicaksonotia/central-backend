<?php

namespace App\Modules\Posyandu\Services;

use App\Modules\Posyandu\Models\KegiatanPosyandu;
use App\Modules\Posyandu\Models\Kunjungan;
use App\Modules\Posyandu\Models\KunjunganPos;
use App\Modules\Posyandu\Models\KelompokSasaran;
use App\Modules\Posyandu\Models\PosyanduPos;
use App\Modules\Posyandu\Models\User;
use App\Modules\Posyandu\Models\Warga;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class KunjunganService
{
    public function __construct(
        protected PetugasContextService $petugasContext
    ) {}

    /**
     * Mendaftarkan warga ke kegiatan Posyandu
     * sekaligus membentuk status setiap POS pemeriksaan.
     */
    public function daftarWarga(
        int $kegiatanId,
        int $wargaId,
        User $user
    ): Kunjungan {
        return DB::connection('posyandu')->transaction(function () use (
            $kegiatanId,
            $wargaId,
            $user
        ) {
            // Ambil kegiatan dan kunci selama proses pendaftaran.
            $kegiatan = KegiatanPosyandu::query()
                ->whereKey($kegiatanId)
                ->lockForUpdate()
                ->firstOrFail();

            // Pastikan petugas memiliki penugasan aktif
            // pada Posyandu kegiatan.
            $petugasPendaftaran = $this->petugasContext->petugasAssignment(
                $user,
                (int) $kegiatan->posyandu_id
            );

            // Pastikan kegiatan sudah dipublikasikan.
            if ($kegiatan->status !== 'published') {
                throw ValidationException::withMessages([
                    'kegiatan_id' => 'Pendaftaran hanya dapat dilakukan pada kegiatan yang sudah dipublikasikan.',
                ]);
            }

            // Ambil data warga.
            $warga = Warga::query()
                ->whereKey($wargaId)
                ->firstOrFail();

            // Pastikan warga terdaftar pada Posyandu kegiatan.
            if ((int) $warga->posyandu_id !== (int) $kegiatan->posyandu_id) {
                throw ValidationException::withMessages([
                    'warga_id' => 'Warga bukan anggota Posyandu pada kegiatan ini.',
                ]);
            }

            // Cegah pendaftaran ganda.
            $sudahTerdaftar = Kunjungan::query()
                ->where('kegiatan_id', $kegiatanId)
                ->where('warga_id', $wargaId)
                ->exists();

            if ($sudahTerdaftar) {
                throw ValidationException::withMessages([
                    'warga_id' => 'Warga sudah terdaftar pada kegiatan ini.',
                ]);
            }

            // Tentukan nomor antrean berikutnya.
            $nomorAntrian = (int) Kunjungan::query()
                ->where('kegiatan_id', $kegiatanId)
                ->max('nomor_antrian') + 1;

            // Hitung usia warga pada tanggal kegiatan.
            $tanggalKegiatan = Carbon::parse($kegiatan->tanggal_kegiatan);
            $tanggalLahir = Carbon::parse($warga->tanggal_lahir);

            if ($tanggalLahir->greaterThan($tanggalKegiatan)) {
                throw ValidationException::withMessages([
                    'warga_id' => 'Tanggal lahir warga tidak valid.',
                ]);
            }

            $usiaBulan = (int) $tanggalLahir->diffInMonths($tanggalKegiatan);

            // Tentukan kelompok sasaran berdasarkan usia.
            $kelompokUsia = KelompokSasaran::query()
                ->where('status', true)
                ->where('usia_min_bulan', '<=', $usiaBulan)
                ->where(function ($query) use ($usiaBulan) {
                    $query->whereNull('usia_max_bulan')
                        ->orWhere('usia_max_bulan', '>=', $usiaBulan);
                })
                ->first();

            if (!$kelompokUsia) {
                throw ValidationException::withMessages([
                    'warga_id' => 'Kelompok usia warga belum tersedia.',
                ]);
            }

            // Ambil POS berdasarkan jenis pemeriksaan
            // yang berlaku untuk kelompok usia warga.
            $posPemeriksaanIds = DB::connection('posyandu')
                ->table('jenis_pemeriksaan')
                ->join(
                    'jenis_pemeriksaan_kelompok',
                    'jenis_pemeriksaan.id',
                    '=',
                    'jenis_pemeriksaan_kelompok.jenis_pemeriksaan_id'
                )
                ->join(
                    'pos_pemeriksaan',
                    'pos_pemeriksaan.id',
                    '=',
                    'jenis_pemeriksaan.pos_pemeriksaan_id'
                )
                ->where('jenis_pemeriksaan.status', true)
                ->where('pos_pemeriksaan.status', true)
                ->where(
                    'jenis_pemeriksaan_kelompok.kelompok_sasaran_id',
                    $kelompokUsia->id
                )
                ->distinct()
                ->pluck('pos_pemeriksaan.id')
                ->map(fn($id) => (int) $id)
                ->all();

            // POS-01 (Pendaftaran) berlaku untuk semua kelompok usia.
            $posPendaftaranId = DB::connection('posyandu')
                ->table('pos_pemeriksaan')
                ->where('kode', 'POS-01')
                ->where('status', true)
                ->value('id');

            if ($posPendaftaranId) {
                $posPemeriksaanIds[] = (int) $posPendaftaranId;
            }

            // POS-04 (Pencatatan dan Keluhan) berlaku
            // untuk semua kelompok usia.
            $posKeluhanId = DB::connection('posyandu')
                ->table('pos_pemeriksaan')
                ->where('kode', 'POS-04')
                ->where('status', true)
                ->value('id');

            if ($posKeluhanId) {
                $posPemeriksaanIds[] = (int) $posKeluhanId;
            }

            // Hilangkan ID POS duplikat.
            $posPemeriksaanIds = array_values(
                array_unique($posPemeriksaanIds)
            );

            // Ambil konfigurasi POS aktif milik Posyandu kegiatan.
            // Relasi posPemeriksaan dimuat sekaligus.
            $daftarPos = PosyanduPos::query()
                ->with('posPemeriksaan')
                ->where('posyandu_id', $kegiatan->posyandu_id)
                ->where('status', true)
                ->whereIn('pos_pemeriksaan_id', $posPemeriksaanIds)
                ->orderBy('urutan')
                ->get();

            // Pastikan POS-01 tersedia dalam konfigurasi Posyandu.
            $posPendaftaran = $daftarPos->first(
                fn($pos) => $pos->posPemeriksaan?->kode === 'POS-01'
            );

            if (!$posPendaftaran) {
                throw ValidationException::withMessages([
                    'posyandu_pos' => 'POS-01 (Pendaftaran) belum dikonfigurasi atau tidak aktif pada Posyandu ini.',
                ]);
            }

            // Waktu pendaftaran POS-01.
            $waktuPendaftaran = now();

            // Buat data kunjungan.
            $kunjungan = Kunjungan::create([
                'kegiatan_id' => $kegiatanId,
                'warga_id' => $wargaId,
                'nomor_antrian' => $nomorAntrian,
                'status' => 'berlangsung',
                'created_by' => $user->id,
            ]);

            // Bentuk status setiap POS.
            foreach ($daftarPos as $pos) {
                $isPendaftaran = (int) $pos->id === (int) $posPendaftaran->id;

                KunjunganPos::create([
                    'kunjungan_id' => $kunjungan->id,
                    'posyandu_pos_id' => $pos->id,

                    'petugas_posyandu_id' => $isPendaftaran
                        ? $petugasPendaftaran->id
                        : null,

                    'status' => $isPendaftaran
                        ? 'completed'
                        : 'waiting',

                    // POS-01 menggunakan nomor antrean utama.
                    'urutan_panggil' => $isPendaftaran
                        ? $nomorAntrian
                        : null,

                    'waktu_mulai' => $isPendaftaran
                        ? $waktuPendaftaran
                        : null,

                    'waktu_selesai' => $isPendaftaran
                        ? $waktuPendaftaran
                        : null,
                ]);
            }

            return $kunjungan->load([
                'warga',
                'kunjunganPos.posyanduPos.posPemeriksaan',
            ]);
        });
    }
}
