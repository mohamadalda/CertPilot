<div align="center">

# CertPilot

**Perbarui sertifikat SSL/TLS di banyak server dari satu panel web, dengan backup, verifikasi, dan rollback otomatis.**

[English](README.en.md) · [Instalasi](docs/instalasi.md) · [Server target](docs/server-target.md) · [Cara kerja](docs/arsitektur.md) · [Keamanan](SECURITY.md)

![Laravel 13](https://img.shields.io/badge/Laravel-13-FF2D20?logo=laravel&logoColor=white)
![Python](https://img.shields.io/badge/Python-3.13-3776AB?logo=python&logoColor=white)
![Ansible](https://img.shields.io/badge/Ansible-core_2.18-EE0000?logo=ansible&logoColor=white)
![Docker](https://img.shields.io/badge/Docker-Compose-2496ED?logo=docker&logoColor=white)

<img src="docs/img/dashboard.png" alt="Dashboard CertPilot: jumlah server, sisa masa berlaku sertifikat, dan domain yang segera kedaluwarsa" width="820">

</div>

Sertifikat wildcard Anda diperpanjang, lalu harus dipasang satu per satu di belasan server. Salah satu file tertukar, service gagal reload, dan situs mati. CertPilot mengerjakan bagian itu: Anda mengunggah sertifikat baru, memilih server, lalu menyetujui rencananya. Bila ada yang gagal, sertifikat lama dipasang kembali.

## Yang bisa dilakukan

- **Menemukan sertifikat sendiri.** Membaca konfigurasi nginx, Apache, HAProxy, Tomcat, dan Traefik, termasuk yang berjalan di Docker.
- **Menunjukkan rencana sebelum mengubah apa pun.** File yang diganti, perintah yang dijalankan, dan domain yang terdampak terlihat dulu. Ada juga mode uji coba tanpa perubahan.
- **Rollback otomatis.** Rollback berjalan di server target, jadi tetap terjadi walaupun koneksi ke panel putus.
- **Memeriksa dari luar.** Pemasangan baru dianggap berhasil setelah domain benar-benar menyajikan sertifikat baru.
- **Server percobaan lebih dulu.** Bila server pertama gagal, sisanya tidak disentuh.
- **Memantau masa berlaku** dengan pengingat lewat email atau Telegram.
- **Bantuan AI, bila Anda mau.** Ollama lokal atau Claude menjelaskan rencana dan menganalisis kegagalan. Semua fitur lain berjalan tanpa AI.

<div align="center">
<img src="docs/img/deployment.png" alt="Halaman deployment: web-01 berhasil, web-02 gagal diverifikasi dan sertifikat lamanya dipasang kembali" width="820">
<br><em>web-02 gagal diverifikasi, jadi sertifikat lamanya langsung dipasang kembali. Semua gambar memakai data contoh.</em>
</div>

## Mulai

Butuh server Linux dengan Docker Compose 2.24 ke atas, memori kosong sekitar 2 GB, dan disk 5 GB.

```bash
git clone https://github.com/mohamadalda/certpilot.git && cd certpilot && cp .env.example .env
```

Isi `PANEL_HOST` dan `PANEL_PORT` di `.env`, lalu:

```bash
scripts/install.sh admin@example.com
```

Password awal tampil sekali di akhir. Buka alamat panel, masuk, dan daftarkan 2FA. Langkah lengkap untuk Ubuntu, pemasangan di belakang nginx, dan pemasangan tanpa internet ada di [panduan instalasi](docs/instalasi.md).

**Pemakaian sehari-hari:**

1. Tambahkan server, cocokkan identitasnya, lalu klik **Siapkan server** dan **Deteksi service**.
2. Unggah sertifikat, private key, dan CA bundle.
3. Buat deployment, pilih server, baca rencananya, lalu setujui.

## Cara kerja

```mermaid
flowchart LR
    U([Admin]) -->|HTTPS + 2FA| P[Panel<br>Laravel]
    P --> E[Eksekutor<br>Python + Ansible]
    E -->|SSH| L[Server Linux<br>helper ssl-txn]
    E -->|WinRM| W[Server Windows<br>helper ssl-txn]
    E -.->|periksa TLS dari luar| L
```

```mermaid
flowchart LR
    A[Backup] --> B[Pasang] --> C[Tes konfigurasi] --> D[Reload] --> F[Verifikasi TLS] --> G([Simpan])
    B & C & D & F -.->|gagal atau koneksi putus| R([Sertifikat lama kembali])
```

Rinciannya ada di [Cara kerja](docs/arsitektur.md).

## Status dukungan

| Target | Status |
| --- | --- |
| nginx, Apache, HAProxy, Tomcat di Linux | Diuji pada service sungguhan di lab |
| nginx dan Traefik di Docker | Diuji pada service sungguhan di lab |
| `sudo` biasa dan sudo-rs | Diuji |
| Service lain | Lewat template buatan sendiri |
| IIS dan service lain di Windows | **Belum diuji di Windows Server sungguhan.** Coba dulu di server non-produksi |

Beberapa susunan hanya dideteksi dan harus ditangani manual. Lihat [batasannya](docs/arsitektur.md#batasan).

## Keamanan

- Private key dan credential dienkripsi (XChaCha20-Poly1305) dan tidak pernah ditampilkan kembali.
- 2FA wajib untuk semua pengguna, dengan tiga peran: Admin, Operator, dan Viewer.
- Di Linux, akun login hanya butuh `sudo` untuk satu helper. Helper itu hanya mengganti file yang memang dipakai service sebagai sertifikat.
- Host key server harus Anda konfirmasi lebih dulu. Rencana yang berubah setelah disetujui tidak dijalankan.
- Data untuk AI disensor dulu, dan perintah dari AI tidak pernah dijalankan tanpa persetujuan admin.

Panel ini menyimpan kunci ke banyak server, jadi batasi aksesnya ke jaringan internal atau VPN. Menemukan celah? Baca [SECURITY.md](SECURITY.md) dan jangan laporkan lewat issue publik.

## Berkontribusi

Laporan hasil uji di Windows Server, adapter service baru, dan terjemahan antarmuka sangat membantu. Mulai dari [CONTRIBUTING.md](CONTRIBUTING.md).

## Lisensi

[MIT](LICENSE), kecuali [`executor/plugins/become/sudo.py`](executor/plugins/become/sudo.py). File itu berasal dari [Ansible](https://github.com/ansible/ansible) dan tetap berlisensi [GPL-3.0 atau lebih baru](executor/plugins/become/COPYING).
