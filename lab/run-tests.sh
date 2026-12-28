#!/usr/bin/env bash
# Uji lab per server secara paralel. Pemakaian: lab/run-tests.sh
cd "$(dirname "$0")" || exit 1
[ -f .env ] || echo "LAB_PASSWORD=$(openssl rand -hex 12)" > .env
docker compose up -d --wait-timeout 120 nginx apache haproxy tomcat sudors dockerhost >/dev/null 2>&1
until docker compose exec -T dockerhost test -f /ready; do sleep 2; done
out=$(mktemp -d); pids=()
run() { docker compose run --rm -T tests pytest -q -p no:cacheprovider tests -k "$2" >"$out/$1" 2>&1 & pids+=($!); names+=("$1"); }
run unit    "not lab and not success and not test_lab.py"
run nginx   "[nginx] or dead_process or dry_run or foreign_path or wrong_host or concurrent or custom"
run apache  "[apache]"
run haproxy "[haproxy]"
run tomcat  "[tomcat]"
run sudo-rs "sudo-rs or sudo_password"
run docker  "[docker-nginx] or [traefik] or embedded"
docker compose run --rm -T --build pwsh >"$out/pwsh" 2>&1 & pids+=($!); names+=(pwsh)
rc=0
for i in "${!pids[@]}"; do
  wait "${pids[$i]}" || rc=1
  echo "== ${names[$i]}: $(tail -1 "$out/${names[$i]}")"; grep -E '^(FAILED|ERROR|GAGAL)' "$out/${names[$i]}"
done
echo "log: $out"; exit $rc
