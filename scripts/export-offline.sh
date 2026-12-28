#!/usr/bin/env bash
# Buat paket instalasi tanpa internet di dist/. Tambahkan --with-ai untuk menyertakan image dan model Ollama.
set -euo pipefail
cd "$(dirname "$0")/.."
OUT=dist/certpilot; rm -rf "$OUT"; mkdir -p "$OUT/scripts"
[ -f .env ] || cp .env.example .env
profile=(); [ "${1:-}" = --with-ai ] && profile=(--profile ai)
docker compose build
docker compose pull mysql redis
[ "${1:-}" != --with-ai ] || docker compose --profile ai pull ollama
docker save $(docker compose ${profile[@]+"${profile[@]}"} config --images | sort -u) | gzip > "$OUT/images.tar.gz"
if [ "${1:-}" = --with-ai ]; then
  docker compose --profile ai up -d ollama
  model=$(sed -n 's/^OLLAMA_MODEL=//p' .env); docker compose exec -T ollama ollama pull "$model"
  docker compose exec -T ollama tar czf - -C /root/.ollama models > "$OUT/ollama-models.tar.gz"
fi
cp docker-compose.yml docker-compose.subnet.yml .env.example "$OUT/"; cp scripts/install.sh "$OUT/scripts/"; cp -R LICENSE README.md SECURITY.md docs "$OUT/"
tar cf dist/certpilot-offline.tar -C dist certpilot && rm -rf "$OUT"
echo "Selesai: dist/certpilot-offline.tar"
