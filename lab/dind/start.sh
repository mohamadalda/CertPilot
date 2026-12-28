echo "root:R$LAB_PASSWORD" | chpasswd
/usr/sbin/sshd
dockerd-entrypoint.sh dockerd > /var/log/dockerd.log 2>&1 &
until docker info >/dev/null 2>&1; do sleep 1; done
mkdir -p /srv/tls /srv/traefik; cd /srv/tls
[ -f key.pem ] || openssl req -x509 -newkey rsa:2048 -nodes -days 20 -subj /CN=app.lab.test -addext "subjectAltName=DNS:app.lab.test" -keyout key.pem -out cert.pem 2>/dev/null
cat > /srv/nginx.conf <<'C'
server { listen 443 ssl; server_name app.lab.test; ssl_certificate /tls/cert.pem; ssl_certificate_key /tls/key.pem; }
C
cp -r /srv/tls /srv/tls2
cat > /srv/traefik/dyn.yml <<'C'
tls:
  stores:
    default:
      defaultCertificate:
        certFile: /tls/cert.pem
        keyFile: /tls/key.pem
C
cat > /srv/embedded.Dockerfile <<'C'
FROM nginx:1.27-alpine
COPY tls /tls
COPY nginx.conf /etc/nginx/conf.d/default.conf
C
docker rm -f web edge baked 2>/dev/null
docker run -d --name web -p 8443:443 -v /srv/tls:/tls:ro -v /srv/nginx.conf:/etc/nginx/conf.d/default.conf:ro nginx:1.27-alpine
docker run -d --name edge -p 9443:443 -v /srv/tls2:/tls:ro -v /srv/traefik:/dyn:ro traefik:v3.3 --entrypoints.websecure.address=:443 --entrypoints.websecure.http.tls=true --providers.file.directory=/dyn --providers.file.watch=true
docker build -q -t baked -f /srv/embedded.Dockerfile /srv && docker run -d --name baked -p 7443:443 baked
touch /ready
wait
