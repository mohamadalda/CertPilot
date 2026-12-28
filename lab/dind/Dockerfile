FROM docker:27-dind
RUN apk upgrade --no-cache && apk add --no-cache openssh-server python3 openssl iproute2 && ssh-keygen -A \
    && echo 'PermitRootLogin yes' >> /etc/ssh/sshd_config
COPY start.sh /start.sh
ENTRYPOINT ["sh", "/start.sh"]
