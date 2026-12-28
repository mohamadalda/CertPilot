<div align="center">

# CertPilot

**Renew SSL/TLS certificates across many servers from one web panel, with backup, verification and automatic rollback.**

[Bahasa Indonesia](README.md)

<img src="docs/img/dashboard.png" alt="CertPilot dashboard: server count, certificate expiry and domains expiring soon" width="820">

</div>

> The user interface and the detailed docs are currently in Indonesian only. Translations are welcome.

Upload the new certificate, choose the servers and approve the plan. CertPilot backs up the old files, installs the new ones, tests the configuration, reloads the service and checks that the domain really serves the new certificate. If any step fails, the old certificate goes back.

## Features

- **Finds certificates itself** in nginx, Apache, HAProxy, Tomcat and Traefik configurations, including services in Docker.
- **Shows the plan first:** files, commands and affected domains. A dry run is available.
- **Rolls back on the target server,** so it still happens if the connection to the panel drops.
- **Canary server first.** If it fails, the others are not touched.
- **Expiry monitoring** with email or Telegram reminders.
- **Optional AI** (local Ollama or Claude) explains plans and failures. Everything else works without it.

## Quick start

You need a Linux host with Docker Compose 2.24 or later, about 2 GB of free memory and 5 GB of disk.

```bash
git clone https://github.com/mohamadalda/certpilot.git && cd certpilot && cp .env.example .env
```

Set `PANEL_HOST` and `PANEL_PORT` in `.env`, then:

```bash
scripts/install.sh admin@example.com
```

The initial password is shown once at the end. Sign in and enrol 2FA.

## Support status

| Target | Status |
| --- | --- |
| nginx, Apache, HAProxy, Tomcat on Linux | Tested against real services in the lab |
| nginx and Traefik in Docker | Tested against real services in the lab |
| Classic `sudo` and sudo-rs | Tested |
| Other services | Through your own templates |
| IIS and other Windows services | **Not yet tested on a real Windows Server** |

## Security

The panel holds access to many servers, so keep it on an internal network or VPN. Report vulnerabilities as described in [SECURITY.md](SECURITY.md), not in a public issue.

## License

[MIT](LICENSE), except [`executor/plugins/become/sudo.py`](executor/plugins/become/sudo.py), which comes from [Ansible](https://github.com/ansible/ansible) and stays under [GPL-3.0 or later](executor/plugins/become/COPYING).
