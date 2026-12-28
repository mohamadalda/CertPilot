set -e
# Password acak dari lab/run-tests.sh, tidak ada yang disimpan di repo
printf 'deploy:D%s\nroot:R%s\n' "$LAB_PASSWORD" "$LAB_PASSWORD" | chpasswd
D=/etc/lab; mkdir -p $D; cd $D
if [ ! -f key.pem ]; then
  openssl req -x509 -newkey rsa:2048 -nodes -days 20 -subj /CN=app.lab.test -addext "subjectAltName=DNS:app.lab.test" -keyout key.pem -out cert.pem 2>/dev/null
  cat cert.pem key.pem > bundle.pem; chmod 600 key.pem bundle.pem
fi
case "$1" in
nginx)
  cat > /etc/nginx/sites-enabled/default <<'C'
server { listen 443 ssl; listen [::]:443 ssl; server_name app.lab.test; ssl_certificate /etc/lab/cert.pem; ssl_certificate_key "/etc/lab/key.pem"; location / { return 200 "ok"; } }
C
  nginx ;;
apache)
  cat > /etc/apache2/sites-enabled/000-default.conf <<'C'
<VirtualHost *:443>
  ServerName app.lab.test
  SSLEngine on
  SSLCertificateFile /etc/lab/cert.pem
  SSLCertificateKeyFile /etc/lab/key.pem
</VirtualHost>
C
  apachectl start ;;
haproxy)
  printf 'global\n  maxconn 100\ndefaults\n  mode http\n  timeout connect 5s\n  timeout client 5s\n  timeout server 5s\nfrontend f\n  bind :443 ssl crt /etc/lab/bundle.pem\n  http-request return status 200\n' > /etc/haproxy/haproxy.cfg
  haproxy -W -D -f /etc/haproxy/haproxy.cfg -p /run/haproxy.pid ;;
tomcat)
  export CATALINA_HOME=/usr/share/tomcat10 CATALINA_BASE=/var/lib/tomcat10
  openssl pkcs12 -export -in cert.pem -inkey key.pem -name web -passout "pass:K$LAB_PASSWORD" -out /etc/lab/ks.p12
  cat > /etc/tomcat10/server.xml <<C
<Server port="-1"><Service name="Catalina">
<Connector port="443" protocol="org.apache.coyote.http11.Http11NioProtocol" SSLEnabled="true" scheme="https" secure="true">
<SSLHostConfig><Certificate certificateKeystoreFile="/etc/lab/ks.p12" certificateKeystorePassword="K$LAB_PASSWORD" certificateKeyAlias="web" type="RSA"/></SSLHostConfig>
</Connector><Engine name="Catalina" defaultHost="localhost"><Host name="localhost" appBase="webapps"/></Engine></Service></Server>
C
  mkdir -p /var/lib/tomcat10/{temp,logs,work}; /usr/share/tomcat10/bin/catalina.sh start ;;
esac
ssh-keygen -A >/dev/null
# sshd diawasi dari sini; uji putus koneksi membuat /run/no-ssh lalu mematikan sshd
set +e
while :; do
  [ -e /run/no-ssh ] || pgrep -f 'sshd: /usr/sbin/sshd' >/dev/null || /usr/sbin/sshd
  sleep 1
done
