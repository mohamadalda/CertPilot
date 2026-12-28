# Berkontribusi

1. Buat issue dulu untuk perubahan besar.
2. Sertakan uji untuk perilaku baru. Perubahan pada `executor/helpers/` harus lulus lab, karena helper berjalan sebagai root di server orang lain.
3. Jangan pernah menyertakan sertifikat, private key, alamat server, atau log dari lingkungan sungguhan. Pakai `example.com` dan `192.0.2.x`.

Uji panel (PHP 8.3 ke atas):

```bash
cd panel && composer install && php artisan test
```

Uji lab dengan service sungguhan di Docker (memori minimal 4 GB):

```bash
lab/run-tests.sh
```

Hapus lab sesudahnya:

```bash
docker compose --project-directory lab down -v
```

Dengan mengirim kontribusi, Anda setuju kontribusi itu berlisensi MIT seperti proyek ini.
