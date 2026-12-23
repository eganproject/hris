<?php

/**
 * Akses dibangun dari satu katalog menu. Setiap baris di sini menjadi satu baris di
 * matriks "Role & Permission" (Kontrol Akses), satu set permission (<key>.<aksi>),
 * dan penjaga rute/menu di sidebar. Menambah menu baru cukup di file ini.
 */
return [
    /** Kolom matriks: aksi => label. */
    'actions' => [
        'view' => 'Lihat',
        'create' => 'Tambah',
        'update' => 'Ubah',
        'delete' => 'Hapus',
        'export' => 'Ekspor',
        'import' => 'Impor',
        // Tiga aksi khusus serah-terima aset. Ditulis sebagai kolom tersendiri, bukan
        // menumpang pada "create"/"update", karena menyerahkan barang ke tangan
        // seseorang, menerimanya kembali, dan memindahkannya antarcabang adalah tiga
        // wewenang yang berbeda bobotnya — dan harus bisa diberikan atau dicabut
        // sendiri-sendiri.
        'assign' => 'Serahkan',
        'return' => 'Terima',
        'transfer' => 'Pindahkan',
        // Mengubah/membatalkan cuti yang SUDAH disetujui atasan. Terpisah dari
        // "update" (memutuskan pengajuan yang masih menunggu) karena mengubah
        // keputusan final lebih berat bobotnya — default hanya HR & superadmin.
        'revise' => 'Ubah Final',
    ],

    /**
     * Menu, dikelompokkan seperti di sidebar. "permissions" hanya diisi bila nama
     * permission-nya tidak mengikuti pola <key>.<aksi> (mis. cakupan data).
     */
    'menus' => [
        'Karyawan' => [
            'employees' => [
                'label' => 'Data Karyawan',
                'actions' => ['view', 'create', 'update', 'delete', 'export', 'import'],
            ],
        ],

        'Absensi' => [
            'attendance-daily' => ['label' => 'Absensi Harian', 'actions' => ['view', 'update']],
            // Berdiri sendiri: peta memuat titik koordinat absen mandiri (rumah, lokasi
            // dinas) — data yang lebih sensitif daripada jam masuk-pulang di papan
            // harian, jadi siapa yang boleh membukanya diputuskan terpisah.
            'attendance-map' => ['label' => 'Peta Absen Mandiri', 'actions' => ['view']],
            'punches' => ['label' => 'Log Punch', 'actions' => ['view', 'update']],
            'corrections' => ['label' => 'Koreksi Absensi', 'actions' => ['view', 'update']],
            'devices' => ['label' => 'Perangkat Absensi', 'actions' => ['view', 'create', 'update', 'delete']],
            // Absen lewat aplikasi HP: "Lihat" = daftar absen aplikasi + HP terdaftar,
            // "Ubah" = meninjau absen yang ditandai dan menyetujui/mencabut HP.
            'mobile-attendance' => ['label' => 'Absen Aplikasi HP', 'actions' => ['view', 'update']],
            // Tablet absensi wajah: "Lihat" = tablet, data wajah, riwayat + foto absen;
            // "Ubah" = daftarkan/cabut tablet, PIN HR & karyawan, hapus wajah, pengaturan.
            'face-tablets' => ['label' => 'Tablet Absensi Wajah', 'actions' => ['view', 'update']],
        ],

        'Jadwal' => [
            'shifts' => ['label' => 'Shift Kerja', 'actions' => ['view', 'create', 'update', 'delete']],
            'holidays' => ['label' => 'Hari Libur', 'actions' => ['view', 'create', 'update', 'delete']],
            'schedule-patterns' => ['label' => 'Pola Jadwal', 'actions' => ['view', 'create', 'update', 'delete']],
            // "import" berdiri sendiri: mengunggah roster sebulan penuh dari Excel
            // berbeda bobotnya dengan mengubah satu sel, dan sebelumnya menumpang pada
            // "update" sehingga tidak bisa diberikan atau dicabut terpisah — bahkan
            // tidak kelihatan di matriks Kontrol Akses.
            'schedules' => ['label' => 'Jadwal Kerja', 'actions' => ['view', 'create', 'update', 'delete', 'import']],
            // Menandai hari sebagai cuti bersama (tidak memotong saldo cuti). Terpisah
            // dari "Ubah" jadwal karena bawaannya hanya untuk HRD & superadmin.
            'collective-leave' => ['label' => 'Cuti Bersama', 'actions' => ['update']],
        ],

        // Grup dan label mengikuti sidebar: baris yang ditaruh di grup lain atau
        // bernama lain (dulu "Lembur (rekap HR)" di grup Absensi) tidak ketemu saat
        // dicari dari nama menunya. Memindahkan baris tidak mengubah nama permission.
        'Cuti & Lembur' => [
            'leave' => ['label' => 'Cuti & Izin', 'actions' => ['view', 'create', 'update', 'delete', 'revise']],
            'leave-types' => ['label' => 'Jenis Cuti', 'actions' => ['view', 'create', 'update', 'delete']],
            'leave-balances' => ['label' => 'Kuota Cuti', 'actions' => ['view', 'update']],
            // "Ubah" = HR boleh mengambil alih keputusan lembur (mis. atasan sedang cuti)
            // dari aplikasi HP. Alur normalnya tetap diputuskan atasan langsung.
            'overtime' => ['label' => 'Lembur', 'actions' => ['view', 'update']],
            'swaps' => ['label' => 'Tukar Jadwal', 'actions' => ['view', 'update']],
        ],

        // Tab "Kabar" di aplikasi HP: pengumuman resmi HR dan moderasi postingan
        // karyawan. Dipisah karena menulis pengumuman ke seluruh perusahaan dan
        // menyembunyikan postingan orang lain adalah dua wewenang yang berbeda.
        'Kabar' => [
            'announcements' => ['label' => 'Pengumuman HR', 'actions' => ['view', 'create', 'update', 'delete']],
            'kabar-moderation' => ['label' => 'Moderasi Kabar', 'actions' => ['view', 'update']],
        ],

        'Aset' => [
            'assets' => ['label' => 'Daftar Aset', 'actions' => ['view', 'create', 'update', 'delete', 'export', 'import']],
            'asset-assignments' => ['label' => 'Serah Terima Aset', 'actions' => ['view', 'assign', 'return', 'transfer']],
            'asset-categories' => ['label' => 'Kategori Aset', 'actions' => ['view', 'create', 'update', 'delete']],
        ],

        'Laporan' => [
            'reports.attendance' => ['label' => 'Rekap Kehadiran', 'actions' => ['view', 'export']],
            'reports.log' => ['label' => 'Log Absensi', 'actions' => ['view', 'export']],
            'reports.leave' => ['label' => 'Rekap Cuti', 'actions' => ['view', 'export']],
            'reports.assets' => ['label' => 'Register Aset', 'actions' => ['view', 'export']],
        ],

        'Organisasi' => [
            'organization' => ['label' => 'Struktur Organisasi', 'actions' => ['view']],
            'branches' => ['label' => 'Lokasi Kerja', 'actions' => ['view', 'create', 'update', 'delete']],
            'departments' => ['label' => 'Divisi', 'actions' => ['view', 'create', 'update', 'delete']],
            'job-positions' => ['label' => 'Jabatan', 'actions' => ['view', 'create', 'update', 'delete']],
        ],

        'Sistem' => [
            'dashboard' => ['label' => 'Dashboard', 'actions' => ['view']],
            'settings' => ['label' => 'Pengaturan', 'actions' => ['view', 'update']],
            'access-control' => ['label' => 'Kontrol Akses', 'actions' => ['view', 'update']],
            // Sengaja tidak diberikan ke hr-manager secara bawaan: jejak audit ikut
            // memuat tindakan HR sendiri, jadi siapa yang boleh membacanya adalah
            // keputusan sadar lewat Kontrol Akses, bukan bawaan peran.
            'activity' => ['label' => 'Aktivitas Pengguna', 'actions' => ['view']],
        ],

        'Self-service' => [
            'my-roster' => ['label' => 'Jadwal Saya', 'actions' => ['view']],
            'my-leave' => ['label' => 'Cuti Saya', 'actions' => ['view']],
            'my-attendance' => ['label' => 'Absensi Saya (koreksi)', 'actions' => ['view']],
            'my-schedule' => ['label' => 'Tukar Jadwal Saya', 'actions' => ['view']],
            'my-overtime' => ['label' => 'Lembur Saya', 'actions' => ['view']],
            'my-assets' => ['label' => 'Aset Saya', 'actions' => ['view']],
        ],

        // Cakupan data: mencentang "Lihat" = boleh melihat SEMUA lokasi & divisi,
        // mengabaikan cakupan yang diatur per pengguna. Lihat App\Support\DataScope.
        'Cakupan Data' => [
            'employees-scope' => [
                'label' => 'Data karyawan: semua lokasi & divisi',
                'actions' => ['view'],
                'permissions' => ['view' => 'employees.view.all'],
            ],
            'attendance-scope' => [
                'label' => 'Absensi, jadwal, cuti & laporan: semua lokasi & divisi',
                'actions' => ['view'],
                'permissions' => ['view' => 'attendance.view.all'],
            ],
            // Aset punya barisnya sendiri: yang dijaga di sini bukan orangnya,
            // melainkan barang milik perusahaan beserta nilai perolehannya —
            // siapa yang boleh melihatnya lintas cabang adalah keputusan terpisah
            // dari siapa yang boleh melihat data absensi.
            'assets-scope' => [
                'label' => 'Aset: semua lokasi & divisi',
                'actions' => ['view'],
                'permissions' => ['view' => 'assets.view.all'],
            ],
        ],
    ],

    /**
     * Isi awal tiap role. ['*'] = seluruh permission. Setelah sistem berjalan, role
     * diatur lewat menu Kontrol Akses — daftar ini hanya dipakai saat seeding.
     */
    'roles' => [
        'superadmin' => ['*'],
        'super-admin' => ['*'],

        // HR pusat: seluruh menu operasional + lihat semua lokasi/divisi, tanpa
        // Kontrol Akses (pengaturan hak akses tetap milik superadmin).
        'hr-manager' => [
            'dashboard.view',
            'employees.view', 'employees.create', 'employees.update', 'employees.delete', 'employees.export', 'employees.import',
            'attendance-daily.view', 'attendance-daily.update',
            'attendance-map.view',
            'mobile-attendance.view', 'mobile-attendance.update',
            'face-tablets.view', 'face-tablets.update',
            'punches.view', 'punches.update',
            'corrections.view', 'corrections.update',
            'overtime.view', 'overtime.update',
            'swaps.view', 'swaps.update',
            'devices.view', 'devices.create', 'devices.update', 'devices.delete',
            'shifts.view', 'shifts.create', 'shifts.update', 'shifts.delete',
            'holidays.view', 'holidays.create', 'holidays.update', 'holidays.delete',
            'schedule-patterns.view', 'schedule-patterns.create', 'schedule-patterns.update', 'schedule-patterns.delete',
            'schedules.view', 'schedules.create', 'schedules.update', 'schedules.delete', 'schedules.import',
            'collective-leave.update',
            'leave.view', 'leave.create', 'leave.update', 'leave.delete', 'leave.revise',
            'leave-types.view', 'leave-types.create', 'leave-types.update', 'leave-types.delete',
            'leave-balances.view', 'leave-balances.update',
            'reports.attendance.view', 'reports.attendance.export',
            'reports.log.view', 'reports.log.export',
            'reports.leave.view', 'reports.leave.export',
            'reports.assets.view', 'reports.assets.export',
            'organization.view',
            'announcements.view', 'announcements.create', 'announcements.update', 'announcements.delete',
            'kabar-moderation.view', 'kabar-moderation.update',
            'branches.view', 'branches.create', 'branches.update', 'branches.delete',
            'departments.view', 'departments.create', 'departments.update', 'departments.delete',
            'job-positions.view', 'job-positions.create', 'job-positions.update', 'job-positions.delete',
            'settings.view', 'settings.update',
            'my-roster.view', 'my-leave.view', 'my-attendance.view', 'my-schedule.view', 'my-overtime.view', 'my-assets.view',
            'employees.view.all', 'attendance.view.all',
        ],

        'employee-reader' => [
            'dashboard.view',
            'employees.view',
        ],

        'employee' => [
            'dashboard.view',
            'my-roster.view',
            'my-leave.view',
            'my-attendance.view',
            'my-schedule.view',
            'my-overtime.view',
            'my-assets.view',
        ],
    ],
];
