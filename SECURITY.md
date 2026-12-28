# Keamanan / Security

## Melaporkan celah

Jangan membuat issue publik. Pakai **Security → Report a vulnerability** di halaman GitHub proyek ini. Sertakan versi, langkah untuk mengulanginya, dan dampaknya. Jangan menyertakan private key, password, atau data server sungguhan.

*Please do not open a public issue. Use **Security → Report a vulnerability** on this GitHub repository, and leave out real keys, passwords and server data.*

## Batas kepercayaan

| Pihak | Yang dicegah |
| --- | --- |
| Akun login di server target (Linux) | Memakai helper untuk membaca, menulis, atau menghapus file yang bukan haknya |
| Server target yang dibobol | Menjalankan skrip di browser admin atau memengaruhi server lain lewat panel |
| Container yang dibobol di server target | Mengarahkan helper ke file di luar volumenya |
| AI | Menjalankan perintah atau menerima rahasia |

Admin panel sengaja dipercaya penuh: template yang ia setujui berjalan sebagai root di server target. Di Windows, akun yang dipakai harus administrator, jadi pembatasan akun login di atas tidak berlaku.

## Yang perlu Anda jaga

- Folder `secrets/` dan file `.env`. Siapa pun yang memegang `master_key` dan database bisa membuka semua credential.
- Akses ke panel. Batasi dengan `PANEL_BIND`, firewall, atau VPN. Port Docker tidak disaring `ufw`.
- `TRUSTED_PROXIES=*` hanya aman bersama `PANEL_BIND=127.0.0.1`.
