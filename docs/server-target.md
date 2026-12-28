# Menyiapkan server target

1. Buat credential, lalu tambah server.
2. **Konfirmasi identitas**: cocokkan sidik host key (SSH) atau sertifikat (WinRM) dengan yang terlihat langsung di server.
3. **Siapkan server**: memasang helper. Di Linux langkah ini butuh sudo penuh satu kali dan `python3`.
4. **Deteksi service**: membaca konfigurasi tanpa mengubah apa pun.

**Linux.** Sesudah disiapkan, akun cukup punya hak sudo untuk `/usr/local/sbin/ssl-txn`; hak sudo lain boleh dicabut. `sudo` biasa dan sudo-rs (bawaan Ubuntu terbaru) sama-sama didukung. Sudo penuh diperlukan lagi hanya saat helper atau template berubah.

**Windows.** Aktifkan WinRM HTTPS (port 5986). Nama host yang didaftarkan harus sama dengan nama di sertifikat WinRM. Akun harus administrator.

**Lokasi sertifikat.** Akun login tidak boleh bisa mengarahkan helper ke file milik root. Karena itu sertifikat ditandai *manual* bila path-nya melewati folder yang bisa diubah akun login lalu menunjuk (lewat symlink) ke file di luar folder itu. Perbaikannya: simpan sertifikat di folder milik root, misalnya `/etc/ssl/`.

**Nama di server target** memakai `ssl-updater`, nama awal proyek ini: `/var/lib/ssl-updater`, `/var/backups/ssl-updater`, `/etc/ssl-updater`, dan `/etc/sudoers.d/ssl-updater`.
