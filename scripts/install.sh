#!/usr/bin/env bash
# Pasang atau perbarui sistem. Aman dijalankan ulang. Pemakaian: scripts/install.sh email-admin@example.com
set -euo pipefail
cd "$(dirname "$0")/.."
ADMIN=${1:-}
die() { echo "GAGAL: $*" >&2; exit 1; }
command -v openssl >/dev/null || die "openssl belum terpasang"
docker info >/dev/null 2>&1 || die "Docker tidak bisa dipakai. Pastikan Docker jalan dan akun ini boleh memakainya (atau pakai sudo)"
v=$(docker compose version --short 2>/dev/null | sed 's/^v//'); [ -n "$v" ] || die "Plugin Docker Compose belum terpasang"
[ "$(printf '%s\n' 2.24.0 "$v" | sort -V | head -1)" = 2.24.0 ] || die "Docker Compose $v terlalu lama, butuh 2.24 ke atas"
[ -f .env ] || cp .env.example .env
chmod 600 .env   # bisa memuat MAIL_PASSWORD
env_get() { sed -n "s/^$1=//p" .env | tail -1; }
HOST=$(env_get PANEL_HOST); PORT=$(env_get PANEL_PORT); BIND=$(env_get PANEL_BIND); PORT=${PORT:-8443}
URL=$(env_get APP_URL); URL=${URL:-https://${HOST:-localhost}:$PORT}
[[ $PORT =~ ^[0-9]+$ ]] && [ "$PORT" -ge 1 ] && [ "$PORT" -le 65535 ] || die "PANEL_PORT tidak sah: $PORT"
# Port yang dipakai panel ini sendiri (saat memperbarui) tidak dianggap bentrok
if ! docker compose port web 8443 2>/dev/null | grep -q ":$PORT\$"; then
  addr=${BIND:-0.0.0.0}; [ "$addr" != 0.0.0.0 ] || addr=127.0.0.1
  if (exec 3<>"/dev/tcp/$addr/$PORT") 2>/dev/null; then die "Port $PORT sudah dipakai sistem lain. Ganti PANEL_PORT di .env"; fi
fi
mkdir -p secrets && chmod 700 secrets
gen() { [ -s "secrets/$1" ] || printf '%s' "$2" > "secrets/$1"; }
gen app_key "base64:$(openssl rand -base64 32)"
gen master_key "$(openssl rand -base64 32)"
gen executor_token "$(openssl rand -hex 32)"
gen db_password "$(openssl rand -hex 24)"
gen redis_password "$(openssl rand -hex 24)"
if [ ! -s secrets/panel.crt ]; then
  host=$(printf %s "$URL" | sed 's#^https\{0,1\}://\([^:/]*\).*#\1#')
  san=DNS; [[ ! $host =~ ^[0-9.]+$ ]] || san=IP
  openssl req -x509 -newkey rsa:2048 -nodes -days 825 -subj "/CN=$host" -addext "subjectAltName=$san:$host" \
    -keyout secrets/panel.key -out secrets/panel.crt 2>/dev/null
fi
# Direktori 0700 yang melindungi di host; container dengan uid lain tetap perlu membaca filenya
chmod 644 secrets/*
if [ -f images.tar.gz ]; then
  echo "Memuat image dari images.tar.gz"; docker load -i images.tar.gz
  docker compose up -d --no-build --pull never
else
  docker compose build   # image worker sama dengan app, jadi harus ada sebelum up
  docker compose up -d
fi
echo "Menunggu panel siap"
for i in $(seq 1 90); do
  docker compose exec -T app php artisan migrate:status >/dev/null 2>&1 && break
  [ "$i" -lt 90 ] || { echo "Panel belum siap. Periksa: docker compose logs app"; exit 1; }
  sleep 2
done
[ -z "$ADMIN" ] || docker compose exec -T app php artisan ssl:user "$ADMIN" --role=admin || true
echo "Panel: $URL"
echo "Cadangkan folder secrets/. Tanpa master_key, credential dan private key tidak bisa dibuka lagi."
