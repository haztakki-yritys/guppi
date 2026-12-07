# Guppi

Guppi is a friendly command line for deploying applications with Kamal. It runs on your own machine and talks to your servers over SSH.

## Features

| Feature | Commands |
|---|---|
| [Accounts](documentation/accounts.md) for Hetzner and Cloudflare | `account:add`, `account:forget`, `account:list`, `account:rename`, `account:token`, `account:use` |
| [Backups](documentation/backups.md), encrypted and locked | `backup:alerts`, `backup:destination`, `backup:install`, `backup:key`, `backup:list`, `backup:restore`, `backup:retention`, `backup:run`, `backup:status`, `backup:verify` |
| [Cloudflare Access](documentation/cloudflare-access.md) | `access`, `access:add`, `access:apply`, `access:people`, `access:remove` |
| [Cloudflare Tunnel](documentation/cloudflare-tunnel.md) for SSH | `server:tunnel` |
| [Database tunnels](documentation/databases.md) | `db:tunnel` |
| [Deploying](documentation/deploying.md) and rolling back | `accessory:boot`, `deploy`, `rollback` |
| [Domains](documentation/domains.md) with HTTPS | `domain:add` |
| [Everyday commands](documentation/commands.md) | `artisan`, `ci:environment`, `console`, `down`, `logs`, `queue`, `schedule`, `shell`, `status`, `up` |
| [Previews](documentation/previews.md) | `preview:deploy`, `preview:destroy`, `preview:list`, `preview:prune` |
| [Readiness checks](documentation/doctor.md) | `doctor` |
| [Servers](documentation/servers.md) in Hetzner Cloud | `server:create`, `server:destroy`, `server:firewall`, `server:provision`, `ssh:alias` |
| [Setting up a project](documentation/setting-up.md) | `environment:add`, `init` |

## Requirements

Guppi needs PHP 8.5, Kamal 2.12 or newer, Docker, git, SSH and the GitHub CLI. See [Installation](documentation/installation.md#requirements) for the details.

## Installing

Download the latest release with the GitHub CLI:

```bash
gh release download --repo haztakki-yritys/guppi --pattern guppi --dir ~/.local/bin --clobber && chmod +x ~/.local/bin/guppi
```

Make sure `~/.local/bin` is on your `PATH`, which macOS doesn't do for you. See [Installation](documentation/installation.md) for updating.

## Documentation

The full documentation is in [`documentation`](documentation/README.md). To work on Guppi itself, see [Contributing](documentation/contributing.md).

## Security

If you discover a security vulnerability, please email [security@haztakki.solutions](mailto:security@haztakki.solutions) instead of opening an issue. See [SECURITY.md](SECURITY.md).

## License

The MIT License (MIT). Please see the [license file](LICENSE.md) for more information.
