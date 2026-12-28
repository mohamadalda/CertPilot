# Cara kerja

| Folder | Isi |
| --- | --- |
| `panel/` | Laravel 13: web, API, antrean, penjadwal, AI, pemantauan |
| `executor/` | Python dan Ansible: validasi sertifikat, koneksi, urutan deployment |
| `executor/helpers/` | `ssl-txn.py` dan `ssl-txn.ps1`, dipasang di server target |
| `lab/` | Service sungguhan di container untuk pengujian |

Transaksi berjalan **di server target**, lepas dari sesi SSH atau WinRM:

1. Mencocokkan rencana dengan konfigurasi saat ini. Hanya file yang memang dipakai service sebagai sertifikat yang boleh diganti, dan perintah tes serta reload ditentukan helper, bukan dikirim dari panel.
2. Memeriksa konfigurasi dan handshake awal, lalu membuat backup dan memverifikasinya.
3. Memasang, menguji konfigurasi, reload, dan memeriksa handshake lokal.
4. Menunggu konfirmasi. Eksekutor memeriksa handshake dari luar, lalu mengirim commit atau rollback.
5. Bila konfirmasi tidak datang (misalnya jaringan putus), helper mengembalikan sertifikat lama sendiri.

Bila server mati di tengah proses, transaksi dipulihkan dari backup saat helper dipanggil berikutnya, yaitu ketika panel memeriksa ulang status (tiap dua menit, sampai sekitar satu jam) atau pada deployment berikutnya.

AI hanya menghasilkan teks penjelasan, pilihan dari daftar tetap, dan draf template. Tidak ada keluaran AI yang dijalankan tanpa persetujuan admin. Isi yang dikirim ke AI disensor dan bisa dilihat di Pengaturan.

## Batasan

- **Sertifikat keystore Tomcat di Linux** butuh `openssl` di server target.
- **Ditangani manual** (terdeteksi, tidak diubah): sertifikat di dalam image Docker, HAProxy `crt-list`, IIS Centralized Certificate Store, sertifikat ganda RSA+ECDSA pada satu server block, dan path yang memakai variabel.
- **Docker di Windows**: nginx dan Apache saja.
- Service harus sudah melayani TLS. Sistem ini mengganti sertifikat, bukan mengaktifkan HTTPS pertama kali.

## Pengujian

```bash
lab/run-tests.sh
```

```bash
cd panel && composer install && php artisan test
```

`lab/e2e.py` menguji panel yang terpasang lewat HTTP, dari login sampai pemulihan. Container `app`, `worker`, `scheduler`, dan `executor` harus tersambung ke jaringan `ssl-lab_default` lebih dulu.

Lab menguji nginx, Apache, HAProxy, Tomcat, nginx di Docker, dan Traefik: pasang, gagal, rollback, dan pemulihan; ditambah koneksi putus (nginx dan Tomcat). Mesin transaksi Windows diuji dengan PowerShell di Linux. **IIS, WinRM, serta Nginx, Apache, dan Tomcat sebagai service Windows belum diuji** karena butuh Windows Server sungguhan.
