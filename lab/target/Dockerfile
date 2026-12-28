FROM debian:12-slim
RUN apt-get update && apt-get install -y --no-install-recommends openssh-server sudo python3 openssl procps iproute2 \
    tini nginx apache2 haproxy tomcat10 default-jre-headless && rm -rf /var/lib/apt/lists/* \
    && mkdir -p /run/sshd && useradd -m -s /bin/bash deploy \
    && echo 'deploy ALL=(ALL) ALL' > /etc/sudoers.d/lab \
    && echo 'PermitRootLogin yes' >> /etc/ssh/sshd_config && a2enmod -q ssl
COPY start.sh /start.sh
ENTRYPOINT ["tini", "-g", "--", "bash", "/start.sh"]
