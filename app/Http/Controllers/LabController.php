<?php

namespace App\Http\Controllers;

use App\Models\AlatLab;
use App\Models\KategoriAlat;
use App\Models\PeminjamanLab;
use App\Models\PeminjamanLabDetail;
use App\Models\PeminjamanRuangan;
use App\Models\PengaturanLab;
use App\Models\Ruangan;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Barryvdh\DomPDF\Facade\Pdf;
use Maatwebsite\Excel\Facades\Excel;
use App\Exports\AsetLabExport;
use Carbon\Carbon;

class LabController extends Controller
{
   // 1. Method indexPublik
    public function indexPublik(Request $request)
    {
        $activeTab = $request->query('tab', 'alat'); // 'alat' atau 'ruangan'

        $query = AlatLab::query();

        if ($request->filled('search')) {
            $query->where(function ($q) use ($request) {
                $q->where('nama_alat', 'like', '%' . $request->search . '%')
                  ->orWhere('kode_alat', 'like', '%' . $request->search . '%');
            });
        }

        if ($request->filled('kategori') && $request->kategori !== 'Semua Alat') {
            $query->where('kategori', $request->kategori);
        }

        $alats = $query->latest()->paginate(12)->withQueryString();

        $stats = [
            'total_alat' => AlatLab::count(),
            'total_tersedia' => AlatLab::sum('stok_tersedia'),
            'kondisi_baik' => AlatLab::where('kondisi', 'Baik')->count(),
        ];

        // Ambil daftar kategori dinamis dari database
        $kategoriList = KategoriAlat::orderBy('nama_kategori')->get();

        // Ambil semua alat yang tersedia untuk katalog keranjang
        $allAlats = AlatLab::where('stok_tersedia', '>', 0)->get(['id', 'kode_alat', 'nama_alat', 'kategori', 'stok_tersedia', 'kondisi', 'gambar']);

        // Ambil data ruangan laboratorium
        $ruangans = Ruangan::where('status', '!=', 'Tidak Aktif')->get();
        $totalRuangTersedia = $ruangans->where('status', 'Tersedia')->count();

        return view('lab.katalog', compact('alats', 'stats', 'allAlats', 'kategoriList', 'ruangans', 'totalRuangTersedia', 'activeTab'));
    }

    // Lacak Status Peminjaman Publik (Tracking Stepper)
    public function lacakPeminjaman(Request $request)
    {
        $search = $request->query('q') ?? $request->query('search');
        $tab = $request->query('tab', 'semua'); // 'semua', 'alat', 'ruangan'
        $peminjamans = collect();
        $peminjamanRuangans = collect();

        if ($search) {
            $keyword = trim($search);

            if (strlen($keyword) < 4) {
                session()->now('error', 'Masukkan minimal 4 karakter Kode Transaksi atau NIM/NIP untuk melacak status.');
            } else {
                $peminjamans = PeminjamanLab::with('details.alat')
                    ->where(function ($q) use ($keyword) {
                        $q->where('kode_transaksi', $keyword)
                          ->orWhere('nim_nip', $keyword);
                    })
                    ->latest()
                    ->get();

                $peminjamanRuangans = PeminjamanRuangan::with('ruangan')
                    ->where(function ($q) use ($keyword) {
                        $q->where('kode_transaksi', $keyword)
                          ->orWhere('nim_nip', $keyword);
                    })
                    ->latest()
                    ->get();
            }
        }

        return view('lab.lacak', compact('peminjamans', 'peminjamanRuangans', 'search', 'tab'));
    }

    // Form Pengajuan Pinjam Multi-Alat Publik (Keranjang Praktikum)
    public function storePeminjamanPublik(Request $request)
    {
        // 0. Honeypot Anti-Bot & Time-Trap Check
        if ($request->filled('hp_field') || ($request->filled('form_loaded_at') && (time() - (int)$request->form_loaded_at < 1))) {
            return back()->with('error', 'Aktivitas pengisian formulir otomatis terdeteksi. Silakan coba kembali secara manual.')->withInput();
        }

        // 0.1 Deteksi Dini Payload SQL Injection & Scanner Keamanan Otomatis
        $suspectFields = [$request->nama_peminjam, $request->nim_nip, $request->prodi, $request->keperluan];
        $sqlInjectionPattern = '/(\b(select|sleep|pg_sleep|benchmark|dbms_pipe|waitfor|delay|union\s+select|information_schema|load_file|into\s+outfile|chr\s*\()\b|--|\/\*|\*\/|@@)/i';

        foreach ($suspectFields as $val) {
            if ($val && preg_match($sqlInjectionPattern, $val)) {
                return back()->with('error', 'Karakter atau kata kunci tidak valid terdeteksi pada isian formulir. Pengajuan ditolak demi keamanan sistem!')->withInput();
            }
        }

        $request->validate([
            'nama_peminjam'       => ['required', 'string', 'max:150', 'regex:/^[a-zA-Z\s.,\'\-]+$/u'],
            'nim_nip'             => ['required', 'string', 'max:50', 'regex:/^[a-zA-Z0-9\/\.\-\s]+$/'],
            'prodi'               => 'required|string|max:100',
            'keperluan'           => 'nullable|string|max:255',
            'tgl_pinjam'          => 'required|date',
            'tgl_kembali_rencana' => 'required|date|after_or_equal:tgl_pinjam',
            'items'               => 'required_without:alat_lab_id|array|min:1',
            'items.*.alat_lab_id' => 'required_with:items|exists:alat_labs,id',
            'items.*.jumlah'      => 'required_with:items|integer|min:1|max:1000',
            'alat_lab_id'         => 'nullable|exists:alat_labs,id',
            'jumlah_pinjam'       => 'nullable|integer|min:1|max:1000',
        ], [
            'nama_peminjam.regex' => 'Nama peminjam hanya boleh berisi huruf dan karakter nama yang valid (tidak boleh mengandung simbol aneh atau script).',
            'nim_nip.regex'       => 'NIM/NIP hanya boleh berisi huruf, angka, garis miring, atau tanda hubung.',
        ]);

        return DB::transaction(function () use ($request) {
            // Persiapkan array item peminjaman
            $items = [];
            if ($request->filled('items') && is_array($request->items)) {
                $items = $request->items;
            } elseif ($request->filled('alat_lab_id')) {
                $items[] = [
                    'alat_lab_id' => $request->alat_lab_id,
                    'jumlah'      => $request->jumlah_pinjam ?? 1,
                ];
            }

            if (empty($items)) {
                return back()->with('error', 'Tidak ada alat laboratorium yang dipilih untuk dipinjam!');
            }

            // 1. Agregasi item per alat_lab_id agar duplikasi baris tidak bisa mengakali validasi stok
            $aggregatedItems = [];
            foreach ($items as $item) {
                $alatId = (int) $item['alat_lab_id'];
                $qty = (int) ($item['jumlah'] ?? $item['jumlah_pinjam'] ?? 1);
                $aggregatedItems[$alatId] = ($aggregatedItems[$alatId] ?? 0) + $qty;
            }

            // 2. Kunci baris alat di dalam transaksi database untuk mencegah race condition
            $lockedAlats = AlatLab::whereIn('id', array_keys($aggregatedItems))
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            foreach ($aggregatedItems as $alatId => $qty) {
                $alat = $lockedAlats->get($alatId);
                if (!$alat) {
                    abort(404);
                }
                if ($qty > $alat->stok_tersedia) {
                    return back()->with('error', "Stok alat '{$alat->nama_alat}' tidak mencukupi! (Tersedia: {$alat->stok_tersedia}, Diminta: {$qty})");
                }
            }

            // 3. Generate kode transaksi unik & aman dari tabrakan konkurensi
            $pengaturan = PengaturanLab::getPengaturan();
            $prefix = $pengaturan->prodi_prefix ?? 'LAB';
            do {
                $kodeTransaksi = $prefix . '-' . date('Ymd') . '-' . Str::upper(Str::random(6));
            } while (PeminjamanLab::where('kode_transaksi', $kodeTransaksi)->exists());

            // 4. Buat header peminjaman
            $peminjaman = PeminjamanLab::create([
                'kode_transaksi'      => $kodeTransaksi,
                'nama_peminjam'       => $request->nama_peminjam,
                'nim_nip'             => $request->nim_nip,
                'prodi'               => $request->prodi,
                'keperluan'           => $request->keperluan ?? 'Praktikum Laboratorium Keperawatan',
                'tgl_pinjam'          => $request->tgl_pinjam,
                'tgl_kembali_rencana' => $request->tgl_kembali_rencana,
                'status'              => 'Menunggu',
            ]);

            // 5. Buat rincian detail alat yang dipinjam (sudah teragregasi)
            foreach ($aggregatedItems as $alatId => $qty) {
                PeminjamanLabDetail::create([
                    'peminjaman_lab_id' => $peminjaman->id,
                    'alat_lab_id'       => $alatId,
                    'jumlah_pinjam'     => $qty,
                ]);
            }

            return back()->with('success', "Pengajuan peminjaman paket alat [{$kodeTransaksi}] berhasil dikirim! Silakan tunggu konfirmasi Laboran.");
        });
    }

    // Dashboard Admin Laboran
    public function adminIndex()
    {
        $alats = AlatLab::latest()->get();
        $peminjamans = PeminjamanLab::with('details.alat')->latest()->paginate(10);

        return view('admin.lab.index', compact('alats', 'peminjamans'));
    }

    // Admin: Tambah Alat Lab
    // Admin: Simpan Alat Baru
    public function storeAlat(Request $request)
    {
        $request->validate([
            'kode_alat'  => 'required|unique:alat_labs,kode_alat',
            'nama_alat'  => 'required|string|max:255',
            'kategori'   => 'required|string',
            'stok_total' => 'required|integer|min:1',
            'kondisi'    => 'required|string',
            'gambar'     => 'nullable|image|mimes:jpeg,png,jpg,webp|max:2048',
        ]);

        $data = [
            'kode_alat'     => $request->kode_alat,
            'nama_alat'     => $request->nama_alat,
            'kategori'      => $request->kategori,
            'stok_total'    => $request->stok_total,
            'stok_tersedia' => $request->stok_total,
            'kondisi'       => $request->kondisi ?? 'Baik',
        ];

        if ($request->hasFile('gambar')) {
            $file = $request->file('gambar');
            $fileName = 'alat-' . time() . '-' . uniqid() . '.' . $file->getClientOriginalExtension();
            $file->move(public_path('images/alat'), $fileName);
            $data['gambar'] = 'images/alat/' . $fileName;
        }

        AlatLab::create($data);

        return back()->with('success', 'Data alat lab berhasil ditambahkan!');
    }

    // Admin: Update Alat Lab
    public function updateAlat(Request $request, $id)
    {
        $alat = AlatLab::findOrFail($id);

        $request->validate([
            'kode_alat'  => 'required|unique:alat_labs,kode_alat,' . $id,
            'nama_alat'  => 'required|string|max:255',
            'kategori'   => 'required|string',
            'stok_total' => 'required|integer|min:1',
            'kondisi'    => 'required|string',
            'gambar'     => 'nullable|image|mimes:jpeg,png,jpg,webp|max:2048',
        ]);

        $sedangDipinjam = PeminjamanLabDetail::where('alat_lab_id', $alat->id)
            ->whereHas('peminjaman', function ($q) {
                $q->where('status', 'Disetujui');
            })
            ->sum('jumlah_pinjam');

        if ($request->stok_total < $sedangDipinjam) {
            return back()->with('error', "Stok total tidak boleh kurang dari jumlah yang sedang dipinjam ({$sedangDipinjam} unit).");
        }

        $stokTersediaBaru = max(0, $request->stok_total - $sedangDipinjam);

        $data = [
            'kode_alat'     => $request->kode_alat,
            'nama_alat'     => $request->nama_alat,
            'kategori'      => $request->kategori,
            'stok_total'    => $request->stok_total,
            'stok_tersedia' => $stokTersediaBaru,
            'kondisi'       => $request->kondisi,
        ];

        if ($request->hasFile('gambar')) {
            if ($alat->gambar && File::exists(public_path($alat->gambar))) {
                File::delete(public_path($alat->gambar));
            }
            $file = $request->file('gambar');
            $fileName = 'alat-' . time() . '-' . uniqid() . '.' . $file->getClientOriginalExtension();
            $file->move(public_path('images/alat'), $fileName);
            $data['gambar'] = 'images/alat/' . $fileName;
        }

        $alat->update($data);
        $alat->syncStok();

        return back()->with('success', "Data alat [{$alat->nama_alat}] berhasil diperbarui!");
    }

    // Admin: Setujui / Tolak / Kembalikan Paket Alat
    public function updateStatusPeminjaman(Request $request, $id)
    {
        $request->validate([
            'status' => 'required|in:Menunggu,Disetujui,Ditolak,Dikembalikan',
            'catatan' => 'nullable|string'
        ]);

        return DB::transaction(function () use ($request, $id) {
            $peminjaman = PeminjamanLab::with('details.alat')->findOrFail($id);
            $statusLama = $peminjaman->status;
            $statusBaru = $request->status;

            if ($statusLama === $statusBaru) {
                return redirect()->back()->with('info', 'Tidak ada perubahan status.');
            }

            // Jika status baru adalah Disetujui (dan sebelumnya belum disetujui), kunci baris alat & cek kecukupan stok
            if ($statusBaru === 'Disetujui' && $statusLama !== 'Disetujui') {
                $alatIds = $peminjaman->details->pluck('alat_lab_id')->filter()->unique()->values()->all();
                $lockedAlats = AlatLab::whereIn('id', $alatIds)->lockForUpdate()->get()->keyBy('id');

                foreach ($peminjaman->details as $detail) {
                    $alat = $lockedAlats->get($detail->alat_lab_id);
                    if (!$alat || $alat->stok_tersedia < $detail->jumlah_pinjam) {
                        $namaAlat = $alat->nama_alat ?? 'Alat';
                        $tersedia = $alat->stok_tersedia ?? 0;
                        return redirect()->back()->with('error', "Stok alat {$namaAlat} tidak mencukupi! (Tersedia: {$tersedia}, Diminta: {$detail->jumlah_pinjam})");
                    }
                }
            }

            // Simpan status baru & waktu realisasi pengembalian
            $peminjaman->status = $statusBaru;
            if ($statusBaru === 'Dikembalikan') {
                $peminjaman->tgl_kembali_realisasi = now();
            }
            if ($request->filled('catatan')) {
                $peminjaman->catatan = $request->catatan;
            }
            $peminjaman->save();

            // Sinkronisasi otomatis stok seluruh alat yang terlibat dalam peminjaman ini
            foreach ($peminjaman->details as $detail) {
                if ($detail->alat) {
                    $detail->alat->syncStok();
                }
            }

            return redirect()->back()->with('success', "Status transaksi peminjaman [{$peminjaman->kode_transaksi}] berhasil diperbarui menjadi {$statusBaru}. Stok alat telah diperbarui otomatis.");
        });
    }

    // Admin: Hapus Alat
    public function destroyAlat($id)
    {
        $alat = AlatLab::findOrFail($id);
        if ($alat->gambar && File::exists(public_path($alat->gambar))) {
            File::delete(public_path($alat->gambar));
        }
        $alat->delete();

        return back()->with('success', 'Data alat lab berhasil dihapus!');
    }

    // Admin: Halaman Kelola Peminjaman Alat
    public function adminPeminjaman(Request $request)
    {
        // Ambil daftar tahun dinamis dari data transaksi di database
        $yearsFromDb = PeminjamanLab::selectRaw('YEAR(tgl_pinjam) as year')
            ->whereNotNull('tgl_pinjam')
            ->distinct()
            ->pluck('year')
            ->map(fn($y) => (int)$y)
            ->filter(fn($y) => $y > 2000)
            ->toArray();

        $currentYear = (int) date('Y');
        if (!in_array($currentYear, $yearsFromDb)) {
            $yearsFromDb[] = $currentYear;
        }
        rsort($yearsFromDb);
        $yearsList = array_values(array_unique($yearsFromDb));

        // Tentukan tahun yang dipilih: Default otomatis ke tahun berjalan (misal: 2026)
        $tahunDipilih = $request->get('tahun', (string) $currentYear);

        $query = PeminjamanLab::with('details.alat');

        // Filter Tahun Transaksi
        if ($tahunDipilih !== 'semua') {
            $query->whereYear('tgl_pinjam', $tahunDipilih);
        }

        // Filter Tanggal
        if ($request->filled('tgl_mulai')) {
            $query->whereDate('tgl_pinjam', '>=', $request->tgl_mulai);
        }
        if ($request->filled('tgl_selesai')) {
            $query->whereDate('tgl_pinjam', '<=', $request->tgl_selesai);
        }

        // Filter Status
        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        // Filter Pencarian Peminjam / Kode Transaksi
        if ($request->filled('search')) {
            $query->where(function ($q) use ($request) {
                $q->where('kode_transaksi', 'like', '%' . $request->search . '%')
                  ->orWhere('nama_peminjam', 'like', '%' . $request->search . '%')
                  ->orWhere('nim_nip', 'like', '%' . $request->search . '%');
            });
        }

        $peminjaman = $query->latest()->paginate(10)->withQueryString();

        // Statistik sesuai filter tahun yang dipilih
        $statsBase = PeminjamanLab::query();
        if ($tahunDipilih !== 'semua') {
            $statsBase->whereYear('tgl_pinjam', $tahunDipilih);
        }

        $stats = [
            'total' => (clone $statsBase)->count(),
            'menunggu' => (clone $statsBase)->where('status', 'Menunggu')->count(),
            'disetujui' => (clone $statsBase)->where('status', 'Disetujui')->count(),
            'dikembalikan' => (clone $statsBase)->where('status', 'Dikembalikan')->count(),
            'ditolak' => (clone $statsBase)->where('status', 'Ditolak')->count(),
            'total_arsip' => PeminjamanLab::count(),
        ];

        // 1. Data Analitik Chart: Tren 7 Hari Terakhir
        $weeklyLabels = [];
        $weeklyData = [];
        for ($i = 6; $i >= 0; $i--) {
            $date = Carbon::today()->subDays($i);
            $weeklyLabels[] = $date->format('d M');
            $weeklyData[] = PeminjamanLab::whereDate('tgl_pinjam', $date)->count();
        }

        // 2. Top 5 Alat Paling Sering Dipinjam
        $topAlat = PeminjamanLabDetail::select('alat_lab_id', DB::raw('sum(jumlah_pinjam) as total_dipinjam'))
            ->with('alat')
            ->groupBy('alat_lab_id')
            ->orderByDesc('total_dipinjam')
            ->limit(5)
            ->get();

        // 3. Peminjaman Terlambat (Overdue)
        $overdueLoans = PeminjamanLab::with('details.alat')
            ->where('status', 'Disetujui')
            ->whereDate('tgl_kembali_rencana', '<', Carbon::today())
            ->get();

        return view('admin.peminjaman.index', compact('peminjaman', 'stats', 'weeklyLabels', 'weeklyData', 'topAlat', 'overdueLoans', 'yearsList', 'tahunDipilih'));
    }

    // Admin: Halaman Kelola Inventaris Alat Lab
    public function adminAlat(Request $request)
    {
        $query = AlatLab::query();

        if ($request->filled('search')) {
            $query->where(function ($q) use ($request) {
                $q->where('nama_alat', 'like', '%' . $request->search . '%')
                  ->orWhere('kode_alat', 'like', '%' . $request->search . '%');
            });
        }

        if ($request->filled('kategori')) {
            $query->where('kategori', $request->kategori);
        }

        $alats = $query->with(['peminjamanDetails.peminjaman'])->latest()->paginate(10)->withQueryString();

        $stats = [
            'total_jenis' => AlatLab::count(),
            'total_stok' => AlatLab::sum('stok_total') ?? 0,
            'stok_tersedia' => AlatLab::sum('stok_tersedia') ?? 0,
            'kondisi_baik' => AlatLab::where('kondisi', 'Baik')->count(),
            'kondisi_rusak' => AlatLab::where('kondisi', '!=', 'Baik')->count(),
        ];

        // Ambil daftar kategori dinamis dari database
        $kategoriList = KategoriAlat::orderBy('nama_kategori')->pluck('nama_kategori')->toArray();

        return view('admin.alat.index', compact('alats', 'stats', 'kategoriList'));
    }

    public function adminLaporan(Request $request)
    {
        $pengaturan = PengaturanLab::getPengaturan();

        // Ambil daftar tahun dinamis untuk filter laporan
        $yearsFromDb = PeminjamanLab::selectRaw('YEAR(tgl_pinjam) as year')
            ->whereNotNull('tgl_pinjam')
            ->distinct()
            ->pluck('year')
            ->map(fn($y) => (int)$y)
            ->filter(fn($y) => $y > 2000)
            ->toArray();

        $currentYear = (int) date('Y');
        if (!in_array($currentYear, $yearsFromDb)) {
            $yearsFromDb[] = $currentYear;
        }
        rsort($yearsFromDb);
        $yearsList = array_values(array_unique($yearsFromDb));

        $tahunDipilih = $request->get('tahun', (string) $currentYear);

        // 1. Data Peminjaman Alat Lab
        $queryPinjam = PeminjamanLab::with('details.alat');
        if ($tahunDipilih !== 'semua') {
            $queryPinjam->whereYear('tgl_pinjam', $tahunDipilih);
        }
        if ($request->filled('tgl_mulai')) {
            $queryPinjam->whereDate('tgl_pinjam', '>=', $request->tgl_mulai);
        }
        if ($request->filled('tgl_selesai')) {
            $queryPinjam->whereDate('tgl_pinjam', '<=', $request->tgl_selesai);
        }
        if ($request->filled('status')) {
            $queryPinjam->where('status', $request->status);
        }
        $peminjaman = $queryPinjam->latest()->paginate(10, ['*'], 'page_peminjaman')->withQueryString();

        $statsBase = PeminjamanLab::query();
        if ($tahunDipilih !== 'semua') {
            $statsBase->whereYear('tgl_pinjam', $tahunDipilih);
        }
        $stats = [
            'total'        => (clone $statsBase)->count(),
            'menunggu'     => (clone $statsBase)->where('status', 'Menunggu')->count(),
            'disetujui'    => (clone $statsBase)->where('status', 'Disetujui')->count(),
            'dikembalikan' => (clone $statsBase)->where('status', 'Dikembalikan')->count(),
            'total_arsip'  => PeminjamanLab::count(),
        ];

        // 2. Data KIR & Alat Lab
        $queryAlat = AlatLab::query();
        if ($request->filled('kategori_kir') && $request->kategori_kir !== '') {
            $queryAlat->where('kategori', $request->kategori_kir);
        }
        $alats = $queryAlat->orderBy('nama_alat', 'asc')->get();

        $kategoriList = KategoriAlat::orderBy('nama_kategori')->get();
        if ($kategoriList->isEmpty()) {
            $kategoriList = AlatLab::distinct()->whereNotNull('kategori')->pluck('kategori')->map(function($kat) {
                return (object)['nama_kategori' => $kat];
            });
        }

        $statsKir = [
            'total_alat'     => AlatLab::count(),
            'total_unit'     => AlatLab::sum('stok_total'),
            'total_tersedia' => AlatLab::sum('stok_tersedia'),
            'kondisi_baik'   => AlatLab::where('kondisi', 'Baik')->count(),
            'kondisi_rusak'  => AlatLab::where('kondisi', '!=', 'Baik')->count(),
        ];

        // 3. Data Peminjaman Ruangan
        $queryRuangan = PeminjamanRuangan::with('ruangan');
        if ($request->filled('tgl_mulai_ruangan')) {
            $queryRuangan->whereDate('tgl_pinjam', '>=', $request->tgl_mulai_ruangan);
        }
        if ($request->filled('tgl_selesai_ruangan')) {
            $queryRuangan->whereDate('tgl_pinjam', '<=', $request->tgl_selesai_ruangan);
        }
        if ($request->filled('status_ruangan')) {
            $queryRuangan->where('status', $request->status_ruangan);
        }
        $peminjamanRuangans = $queryRuangan->latest()->paginate(10, ['*'], 'page_ruangan')->withQueryString();

        $ruangans = Ruangan::all();

        return view('admin.laporan.index', compact(
            'peminjaman',
            'stats',
            'alats',
            'kategoriList',
            'statsKir',
            'pengaturan',
            'peminjamanRuangans',
            'ruangans',
            'yearsList',
            'tahunDipilih'
        ));
    }

    // Update Pejabat Penandatangan Dokumen KIR
    public function updateTtdKir(Request $request)
    {
        $request->validate([
            'nama_ketua'         => 'required|string|max:255',
            'nip_ketua'          => 'nullable|string|max:100',
            'nama_kabag_sarpras' => 'required|string|max:255',
            'nip_kabag_sarpras'  => 'nullable|string|max:100',
            'kepala_lab'         => 'required|string|max:255',
            'nip_kepala_lab'     => 'nullable|string|max:100',
            'kota_dokumen'       => 'nullable|string|max:100',
            'tanggal_dokumen'    => 'nullable|date',
        ]);

        $pengaturan = PengaturanLab::getPengaturan();
        $pengaturan->update([
            'nama_ketua'         => $request->nama_ketua,
            'nip_ketua'          => $request->nip_ketua,
            'nama_kabag_sarpras' => $request->nama_kabag_sarpras,
            'nip_kabag_sarpras'  => $request->nip_kabag_sarpras,
            'kepala_lab'         => $request->kepala_lab,
            'nip_kepala_lab'     => $request->nip_kepala_lab,
            'kota_dokumen'       => $request->kota_dokumen ?? 'Malang',
            'tanggal_dokumen'    => $request->tanggal_dokumen ?? date('Y-m-d'),
        ]);

        if ($request->ajax() || $request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => 'Pejabat penandatangan KIR berhasil disimpan secara permanen!'
            ]);
        }

        return redirect()->back()->with('success', 'Pejabat penandatangan KIR berhasil disimpan secara permanen!');
    }

    // Export Excel Aset Alat Lab (KIR)
    public function exportAsetLabExcel(Request $request)
    {
        $kategori = $request->kategori;
        $filename = 'KIR_Alat_Lab_' . ($kategori ? str_replace(' ', '_', $kategori) : 'Global') . '_' . date('Ymd_His') . '.xlsx';

        return Excel::download(new AsetLabExport($kategori), $filename);
    }

    // Cetak PDF Kartu Inventaris Alat Lab (KIR)
    public function cetakKirPdf(Request $request)
    {
        $kategoriSelected = $request->kategori;
        $query = AlatLab::query();

        if ($kategoriSelected) {
            $query->where('kategori', $kategoriSelected);
        }

        $alats = $query->orderBy('nama_alat', 'asc')->get();
        $pengaturan = PengaturanLab::getPengaturan();

        if ($request->filled('tanggal_dokumen')) {
            $pengaturan->tanggal_dokumen = $request->tanggal_dokumen;
        }

        $pdf = Pdf::loadView('admin.laporan.kir_pdf', compact('alats', 'pengaturan', 'kategoriSelected'))
            ->setPaper('a4', 'portrait');

        $filename = 'KIR_Alat_Lab_' . ($kategoriSelected ? str_replace(' ', '_', $kategoriSelected) : 'Semua') . '_' . date('Ymd') . '.pdf';
        return $pdf->stream($filename);
    }

    // Export Laporan ke Excel CSV Resmi (dengan UTF-8 BOM)
    public function exportLaporanCsv(Request $request)
    {
        $query = PeminjamanLab::with('details.alat');

        // Filter Tahun
        $tahun = $request->get('tahun', date('Y'));
        if ($tahun && $tahun !== 'semua') {
            $query->whereYear('tgl_pinjam', $tahun);
        }

        if ($request->filled('tgl_mulai')) {
            $query->whereDate('tgl_pinjam', '>=', $request->tgl_mulai);
        }
        if ($request->filled('tgl_selesai')) {
            $query->whereDate('tgl_pinjam', '<=', $request->tgl_selesai);
        }
        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        $peminjaman = $query->latest()->get();

        $tahunLabel = ($tahun === 'semua') ? 'Semua_Tahun' : 'Tahun_' . $tahun;
        $filename = 'Rekap_Peminjaman_Lab_' . $tahunLabel . '_' . date('Ymd_His') . '.csv';
        $headers = [
            "Content-type"        => "text/csv; charset=UTF-8",
            "Content-Disposition" => "attachment; filename={$filename}",
            "Pragma"              => "no-cache",
            "Cache-Control"       => "must-revalidate, post-check=0, pre-check=0",
            "Expires"             => "0"
        ];

        $callback = function() use($peminjaman) {
            $file = fopen('php://output', 'w');
            // Menambahkan UTF-8 BOM agar terbaca sempurna di Microsoft Excel
            fputs($file, "\xEF\xBB\xBF");

            // Header Kolom
            fputcsv($file, [
                'No',
                'Kode Transaksi',
                'Nama Peminjam',
                'NIM / NIP',
                'Program Studi',
                'Keperluan',
                'Daftar Peralatan Medis (Qty)',
                'Total Unit',
                'Tgl Pinjam',
                'Tgl Rencana Kembali',
                'Tgl Realisasi Kembali',
                'Status',
                'Catatan Laboran'
            ]);

            foreach ($peminjaman as $idx => $p) {
                $alatItems = [];
                foreach ($p->details as $d) {
                    $alatItems[] = ($d->alat->nama_alat ?? 'Alat Dihapus') . ' (' . $d->jumlah_pinjam . 'x)';
                }

                fputcsv($file, [
                    $idx + 1,
                    $this->sanitizeCsvValue($p->kode_transaksi ?? ('TRX-' . $p->id)),
                    $this->sanitizeCsvValue($p->nama_peminjam),
                    $this->sanitizeCsvValue($p->nim_nip),
                    $this->sanitizeCsvValue($p->prodi),
                    $this->sanitizeCsvValue($p->keperluan),
                    $this->sanitizeCsvValue(implode('; ', $alatItems)),
                    $p->details->sum('jumlah_pinjam'),
                    $p->tgl_pinjam ? Carbon::parse($p->tgl_pinjam)->format('d/m/Y') : '-',
                    $p->tgl_kembali_rencana ? Carbon::parse($p->tgl_kembali_rencana)->format('d/m/Y') : '-',
                    $p->tgl_kembali_realisasi ? Carbon::parse($p->tgl_kembali_realisasi)->format('d/m/Y') : '-',
                    $this->sanitizeCsvValue($p->status),
                    $this->sanitizeCsvValue($p->catatan ?? '-')
                ]);
            }

            fclose($file);
        };

        return response()->stream($callback, 200, $headers);
    }

    /**
     * Cegah CSV Formula Injection saat file dibuka di Excel/Spreadsheet.
     */
    private function sanitizeCsvValue($value): string
    {
        $str = (string) ($value ?? '');
        if ($str !== '' && preg_match('/^[=+\-@\t\r]/', $str)) {
            return "'" . $str;
        }
        return $str;
    }

    public function cetakLaporanPdf(Request $request)
    {
        $query = PeminjamanLab::with('details.alat');

        // Filter Tahun
        $tahunDipilih = $request->get('tahun', date('Y'));
        if ($tahunDipilih && $tahunDipilih !== 'semua') {
            $query->whereYear('tgl_pinjam', $tahunDipilih);
        }

        if ($request->filled('tgl_mulai')) {
            $query->whereDate('tgl_pinjam', '>=', $request->tgl_mulai);
        }
        if ($request->filled('tgl_selesai')) {
            $query->whereDate('tgl_pinjam', '<=', $request->tgl_selesai);
        }
        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        $peminjaman = $query->latest()->get();
        $pengaturan = PengaturanLab::getPengaturan();

        $tahunLabel = ($tahunDipilih === 'semua') ? 'Semua_Tahun' : 'Tahun_' . $tahunDipilih;
        $filename = 'Laporan_Peminjaman_Lab_' . $tahunLabel . '_' . date('Ymd') . '.pdf';

        $pdf = Pdf::loadView('admin.laporan.pdf', compact('peminjaman', 'pengaturan', 'tahunDipilih'));
        return $pdf->stream($filename);
    }

    // Admin: Halaman Pengaturan Sistem & Profil Lab Prodi
    public function adminPengaturan()
    {
        $pengaturan = PengaturanLab::getPengaturan();
        return view('admin.pengaturan.index', compact('pengaturan'));
    }

    // Admin: Update Pengaturan Sistem
    public function updatePengaturan(Request $request)
    {
        $request->validate([
            'nama_sistem'        => 'required|string|max:255',
            'nama_prodi'         => 'required|string|max:255',
            'nama_institusi'     => 'required|string|max:255',
            'unit_laboratorium'  => 'required|string|max:255',
            'kepala_lab'         => 'required|string|max:255',
            'nip_kepala_lab'     => 'nullable|string|max:100',
            'nama_ketua'         => 'nullable|string|max:255',
            'nip_ketua'          => 'nullable|string|max:100',
            'nama_kabag_sarpras' => 'nullable|string|max:255',
            'nip_kabag_sarpras'  => 'nullable|string|max:100',
            'kota_dokumen'       => 'nullable|string|max:100',
            'alamat_institusi'   => 'required|string|max:255',
            'kontak_lab'         => 'nullable|string|max:100',
            'logo'               => 'nullable|image|mimes:jpeg,png,jpg,webp,svg|max:2048',
        ]);

        $pengaturan = PengaturanLab::getPengaturan();

        $data = [
            'nama_sistem'        => $request->nama_sistem,
            'nama_prodi'         => $request->nama_prodi,
            'nama_institusi'     => $request->nama_institusi,
            'unit_laboratorium'  => $request->unit_laboratorium,
            'kepala_lab'         => $request->kepala_lab,
            'nip_kepala_lab'     => $request->nip_kepala_lab ?? '-',
            'alamat_institusi'   => $request->alamat_institusi,
            'kontak_lab'         => $request->kontak_lab,
        ];

        if ($request->filled('nama_ketua')) {
            $data['nama_ketua'] = $request->nama_ketua;
        }
        if ($request->filled('nip_ketua')) {
            $data['nip_ketua'] = $request->nip_ketua;
        }
        if ($request->filled('nama_kabag_sarpras')) {
            $data['nama_kabag_sarpras'] = $request->nama_kabag_sarpras;
        }
        if ($request->filled('nip_kabag_sarpras')) {
            $data['nip_kabag_sarpras'] = $request->nip_kabag_sarpras;
        }
        if ($request->filled('kota_dokumen')) {
            $data['kota_dokumen'] = $request->kota_dokumen;
        }

        // Handle upload logo baru jika ada & hapus logo kustom lama
        if ($request->hasFile('logo')) {
            if ($pengaturan->logo_path && $pengaturan->logo_path !== 'images/logo-stikes.png' && File::exists(public_path($pengaturan->logo_path))) {
                File::delete(public_path($pengaturan->logo_path));
            }
            $file = $request->file('logo');
            $fileName = 'logo-stikes-' . time() . '.' . $file->getClientOriginalExtension();
            $file->move(public_path('images'), $fileName);
            $data['logo_path'] = 'images/' . $fileName;
        }

        $pengaturan->update($data);

        return back()->with('success', 'Pengaturan nama sistem dan profil laboratorium berhasil diperbarui!');
    }

    // Admin: Halaman Kelola Pengguna / User Management
    public function adminUsers(Request $request)
    {
        abort_unless(auth()->user()?->isAdminIt(), 403, 'Akses ditolak. Halaman ini khusus Administrator IT.');
        $query = User::query();

        if ($request->filled('search')) {
            $query->where(function ($q) use ($request) {
                $q->where('name', 'like', '%' . $request->search . '%')
                  ->orWhere('email', 'like', '%' . $request->search . '%');
            });
        }

        if ($request->filled('role')) {
            $query->where('role', $request->role);
        }

        $users = $query->latest()->paginate(10)->withQueryString();

        $stats = [
            'total'     => User::count(),
            'admin_it'  => User::where('role', 'admin_it')->count(),
            'laboran'   => User::where('role', 'laboran')->count(),
        ];

        return view('admin.users.index', compact('users', 'stats'));
    }

    // Admin: Tambah User Baru
    public function storeUser(Request $request)
    {
        abort_unless(auth()->user()?->isAdminIt(), 403, 'Akses ditolak. Halaman ini khusus Administrator IT.');
        $request->validate([
            'name'     => 'required|string|max:255',
            'email'    => 'required|string|email|max:255|unique:users,email',
            'password' => 'required|string|min:6',
            'role'     => 'required|in:admin_it,laboran',
        ]);

        User::create([
            'name'     => $request->name,
            'email'    => $request->email,
            'password' => Hash::make($request->password),
            'role'     => $request->role,
        ]);

        return back()->with('success', 'Akun pengguna baru berhasil ditambahkan!');
    }

    // Admin: Update User
    public function updateUser(Request $request, $id)
    {
        abort_unless(auth()->user()?->isAdminIt(), 403, 'Akses ditolak. Halaman ini khusus Administrator IT.');
        $user = User::findOrFail($id);

        $request->validate([
            'name'     => 'required|string|max:255',
            'email'    => 'required|string|email|max:255|unique:users,email,' . $id,
            'role'     => 'required|in:admin_it,laboran',
            'password' => 'nullable|string|min:6',
        ]);

        $data = [
            'name'  => $request->name,
            'email' => $request->email,
            'role'  => $request->role,
        ];

        if ($request->filled('password')) {
            $data['password'] = Hash::make($request->password);
        }

        $user->update($data);

        return back()->with('success', 'Data akun pengguna berhasil diperbarui!');
    }

    // Admin: Hapus User
    public function destroyUser($id)
    {
        abort_unless(auth()->user()?->isAdminIt(), 403, 'Akses ditolak. Halaman ini khusus Administrator IT.');
        $user = User::findOrFail($id);

        // Proteksi: Tidak boleh menghapus akun yang sedang login
        if (auth()->id() == $user->id) {
            return back()->with('error', 'Anda tidak dapat menghapus akun Anda sendiri yang sedang aktif!');
        }

        // Proteksi: Minimal harus tersisa 1 Admin IT
        if ($user->role === 'admin_it' && User::where('role', 'admin_it')->count() <= 1) {
            return back()->with('error', 'Tidak dapat menghapus akun Admin IT terakhir di sistem!');
        }

        $user->delete();

        return back()->with('success', 'Akun pengguna berhasil dihapus dari sistem.');
    }

    // ==========================================
    // Master Kategori Praktikum CRUD
    // ==========================================
    public function adminKategori(Request $request)
    {
        $kategoris = KategoriAlat::withCount('alats')->orderBy('nama_kategori')->get();
        return view('admin.kategori.index', compact('kategoris'));
    }

    public function storeKategori(Request $request)
    {
        $request->validate([
            'nama_kategori' => 'required|string|max:100|unique:kategori_alats,nama_kategori',
            'ikon'          => 'nullable|string|max:50',
            'deskripsi'     => 'nullable|string|max:500',
        ]);

        KategoriAlat::create([
            'nama_kategori' => trim($request->nama_kategori),
            'ikon'          => $request->ikon ?: 'bi-grid-fill',
            'deskripsi'     => $request->deskripsi,
        ]);

        return redirect()->route('admin.kategori.index')->with('success', 'Kategori praktikum baru berhasil ditambahkan!');
    }

    public function updateKategori(Request $request, $id)
    {
        $kategori = KategoriAlat::findOrFail($id);

        $request->validate([
            'nama_kategori' => 'required|string|max:100|unique:kategori_alats,nama_kategori,' . $id,
            'ikon'          => 'nullable|string|max:50',
            'deskripsi'     => 'nullable|string|max:500',
        ]);

        $oldName = $kategori->nama_kategori;
        $newName = trim($request->nama_kategori);

        $kategori->update([
            'nama_kategori' => $newName,
            'ikon'          => $request->ikon ?: 'bi-grid-fill',
            'deskripsi'     => $request->deskripsi,
        ]);

        // Jika nama kategori berubah, update juga alat-alat yang menggunakan kategori lama
        if ($oldName !== $newName) {
            AlatLab::where('kategori', $oldName)->update(['kategori' => $newName]);
        }

        return redirect()->route('admin.kategori.index')->with('success', 'Data kategori praktikum berhasil diperbarui!');
    }

    public function destroyKategori($id)
    {
        $kategori = KategoriAlat::withCount('alats')->findOrFail($id);

        // Proteksi jika kategori masih digunakan oleh alat
        if ($kategori->alats_count > 0) {
            return redirect()->route('admin.kategori.index')->with('error', 'Kategori tidak dapat dihapus karena masih digunakan oleh ' . $kategori->alats_count . ' unit peralatan lab!');
        }

        $kategori->delete();

        return redirect()->route('admin.kategori.index')->with('success', 'Kategori praktikum berhasil dihapus!');
    }
}