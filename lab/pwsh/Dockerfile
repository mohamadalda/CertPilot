# Menjalankan helper Windows dengan PowerShell di Linux: menguji mesin transaksi dan adapter nginx.
# Tidak menguji IIS, service Windows, maupun WinRM.
FROM debian:12-slim
ARG TARGETARCH PWSH=7.4.6
RUN apt-get update && apt-get install -y --no-install-recommends nginx openssl curl ca-certificates libicu72 && rm -rf /var/lib/apt/lists/* \
    && mkdir /opt/pwsh && curl -fsSL "https://github.com/PowerShell/PowerShell/releases/download/v${PWSH}/powershell-${PWSH}-linux-$([ "$TARGETARCH" = arm64 ] && echo arm64 || echo x64).tar.gz" | tar xz -C /opt/pwsh \
    && chmod +x /opt/pwsh/pwsh && ln -s /opt/pwsh/pwsh /usr/bin/pwsh
COPY test.ps1 /test.ps1
CMD ["pwsh", "-NoProfile", "-File", "/test.ps1"]
