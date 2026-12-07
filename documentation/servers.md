# Servers

- [Introduction](#introduction)
- [Server settings](#server-settings)
- [Creating a server](#creating-a-server)
- [Running `server:create` again](#running-servercreate-again)
- [Sharing a server](#sharing-a-server)
- [Provisioning a server](#provisioning-a-server)
- [Connecting over SSH](#connecting-over-ssh)
- [Host keys](#host-keys)
- [SSH aliases](#ssh-aliases)
- [The firewall](#the-firewall)
- [Deleting a server](#deleting-a-server)

## Introduction

Guppi creates servers in Hetzner Cloud, installs what they need and keeps them behind a Hetzner Cloud Firewall. It asks for a Hetzner Cloud API token the first time, and saves it in an [account](accounts.md).

## Server settings

The server's settings live under `server` in `guppi.yml`:

```yaml
server:
  name: app
  type: cx33
  location: fsn1
  image: ubuntu-24.04
  ssh_keys: [laptop]
  user: guppi
  swap: 4G
  reboot_time: '04:00'
  firewall: app
  ssh_from: []
```

- `address` is the server's address, which `guppi server:create` saves.
- `firewall` names the Hetzner Cloud Firewall. It defaults to the server's name.
- `image` is the operating system. It defaults to `ubuntu-24.04`.
- `location` is the Hetzner location, such as `fsn1`.
- `name` is the server's name in Hetzner Cloud.
- `reboot_time` is when the server restarts if updates need it. It's always UTC, and defaults to `04:00`.
- `ssh_from` lists the address ranges that may reach SSH through the firewall, such as `203.0.113.7/32`.
- `ssh_keys` lists the Hetzner SSH keys that may sign in.
- `swap` is the size of the swap file. It defaults to `2G`.
- `type` is the Hetzner server type, such as `cx33`.
- `user` is the user Guppi and Kamal sign in as. It can't be root, and defaults to `guppi`.

## Creating a server

```bash
guppi server:create
```

`guppi server:create` creates the server in Hetzner Cloud. It asks for the server's name, offering the project's name. Without a terminal it needs `server.name` in `guppi.yml`, so it never picks up a server another project named. When `guppi.yml` leaves out the location, type or SSH keys, it asks for those too. It lists only the server types Hetzner sells in that location, with their price. When the Hetzner project has no SSH keys, it offers to add yours from `~/.ssh` or your SSH agent.

Guppi labels the server with the project's name, so other projects that share it can name it before deleting the server or changing its firewall.

The server starts behind a Hetzner Cloud Firewall named after the server. The firewall lets only your machine's addresses reach SSH, its IPv4 address and its IPv6 network, or the addresses in `ssh_from`. The web ports stay open so Let's Encrypt can issue certificates.

Then it saves your choices and the server's address in `guppi.yml`. It points Kamal's deploy files at the new server, previews included, replacing the placeholder from `guppi init` or the old server's address. It also matches the build architecture to the server.

Next, [provision the server](#provisioning-a-server).

## Running `server:create` again

`guppi server:create` is safe to run again:

- If another server in the Hetzner project has the saved address, it stops. Set `server.name`, or remove `server.address`.
- If `guppi.yml` points at a server that no longer exists, it creates a replacement.
- If the server in `guppi.yml` exists, it says so and doesn't create another.
- If the server is still starting, it waits, then says what to run next.
- If the server is off, it says so. Power it on in the Hetzner Console, then run it again.
- If the wait is stopped or times out, it says the server is saved in `guppi.yml`. Run it again to keep waiting. Stopping it with Ctrl+C exits with status 130.
- If Hetzner refuses the request, such as when the token is wrong, it says so.

When it finds a server Guppi didn't make, it asks before using it for the project.

## Sharing a server

Several projects can share one server. Run `guppi init` in each, then `guppi server:create`, and give the same server name each time. The first project creates the server. Later ones find it and deploy to it.

Each project that creates or finds the server adds a label to it in Hetzner Cloud, such as `guppi-project.example`. A later project also learns the server's [host key](#host-keys) and pins it in its own `.guppi/known_hosts`.

The projects share the server's firewall too, so keep `ssh_from` the same in each. `guppi server:firewall` and `guppi server:destroy` name the other projects from the labels, or say there may be others when the server has none.

## Provisioning a server

```bash
guppi server:provision --host=203.0.113.7 --user=root
```

`guppi server:provision` installs Docker with log rotation and a current rclone, adds swap, turns on automatic security updates and creates the `user`. Any Docker settings already on the server are kept. It waits for cloud-init and the first package updates to finish.

Last, it turns off root and password sign-in, but only once the new user can sign in and Kamal signs in as that user.

Use `--host` and `--user=root` for a brand new server. Without them, it connects the way Kamal does.

If `CLOUDFLARE_TUNNEL_TOKEN` is set and the server has no tunnel token yet, it also connects the server to that tunnel. It never replaces a different token already on the server, and never restarts a `cloudflared` that already runs, so provisioning through the tunnel keeps its own connection. [`guppi server:tunnel`](cloudflare-tunnel.md) owns the server's tunnel token, so use it to reach SSH through Cloudflare Tunnel or to change the tunnel.

## Connecting over SSH

Guppi connects to the primary host that Kamal reports, with Kamal's SSH user and port. Anything else goes in your `~/.ssh/config`. Guppi doesn't read Kamal's `ssh.proxy` setting, so put a bastion in `~/.ssh/config` too.

## Host keys

Guppi keeps each server's SSH host key in `.guppi/known_hosts`, and gives Kamal the same key. Commit it, so every machine and every GitHub runner checks it is talking to the real server.

Before Kamal runs, Guppi checks every host in Kamal's config this way and gives Kamal the same keys, because Kamal trusts the first key it sees for a host it doesn't know. When the `CI` variable is set, as it is in GitHub Actions, Guppi only trusts the committed key.

`guppi server:create` makes the new server's host key itself and hands it to the server through cloud-init, so even the first connection checks it. Hetzner keeps cloud-init's settings where any program on the server can read them. So `guppi server:provision` replaces that key with a new one the server makes, over the connection the first key protected.

When `guppi server:create` finds a server another project created, it asks the server for its key and pins it in `.guppi/known_hosts`, then reminds you to check it matches the key in the other project's `.guppi/known_hosts`. If the server doesn't answer, copy that project's line for the server into this project's file.

If a new server gets an old server's address, run `guppi server:provision --new-server` to forget the old key.

## SSH aliases

```bash
guppi ssh:alias
```

`guppi ssh:alias` adds an environment's server to `~/.ssh/config`, so `ssh example` signs in with Kamal's address, user and port. The default environment's alias is the project's name, and other environments add their own, such as `example-qa`. Pass a name to choose another.

The alias checks the server against `.guppi/known_hosts`, and goes above any `Host *` block so its settings win. `--proxy-command` adds a ProxyCommand, such as `cloudflared access ssh --hostname %h`. `--remove` removes the alias again.

Guppi only changes aliases it added, keeps a linked `~/.ssh/config` a link, and leaves the rest of the file as it was. [`guppi server:tunnel`](cloudflare-tunnel.md) adds the alias for you.

## The firewall

```bash
guppi server:firewall
```

`guppi server:firewall` updates the server's firewall so only Cloudflare can reach ports 80 and 443. Run it once Cloudflare proxies the domains.

SSH stays closed unless `ssh_from` lists addresses, so check that [SSH through the tunnel](cloudflare-tunnel.md) works first. Guppi warns you and asks first, or needs `--force` without a terminal.

- `--allow-this-machine` adds your machine's addresses to `ssh_from` first.
- `--force` applies the rules without asking.
- `--keep-web-open` only changes who may reach SSH, and leaves ports 80 and 443 open to everyone.

Guppi only changes firewalls it made, and asks before it uses a server it didn't make. When other projects [share the server](#sharing-a-server), the new rules replace theirs, so Guppi names them first.

## Deleting a server

```bash
guppi server:destroy
```

`guppi server:destroy` deletes the server in Hetzner Cloud after you type its name, or straight away with `--force`. Every project on the server goes with it, so first it names the other projects that [share it](#sharing-a-server), or warns that there may be some when the server has no labels. Then it lists the Cloudflare DNS records that point at it and asks which to delete. Kamal keeps its address, so the next `guppi server:create` moves it to the new server.
