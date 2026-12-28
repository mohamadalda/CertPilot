#!/usr/bin/env bash
# Buat paket untuk dipasang di server yang punya internet: dist/certpilot.tar.gz (tanpa rahasia dan data)
set -euo pipefail
cd "$(dirname "$0")/.."
mkdir -p dist; d=$(mktemp -d); trap 'rm -rf "$d"' EXIT; mkdir "$d/certpilot"
tar cf - --exclude=node_modules --exclude=vendor --exclude=.env --exclude='*.sqlite' --exclude=__pycache__ --exclude=.DS_Store --exclude=.pytest_cache \
  --exclude='panel/storage/logs/*.log' --exclude='panel/storage/framework/views/*.php' --exclude='panel/bootstrap/cache/*.php' \
  docker-compose.yml docker-compose.subnet.yml .env.example .gitignore LICENSE README.md README.en.md SECURITY.md CONTRIBUTING.md docs scripts panel executor | tar xf - -C "$d/certpilot"
COPYFILE_DISABLE=1 tar czf dist/certpilot.tar.gz -C "$d" certpilot
echo "Selesai: dist/certpilot.tar.gz"
