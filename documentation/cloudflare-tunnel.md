# Cloudflare Tunnel

- [Introduction](#introduction)
- [Before you start](#before-you-start)
- [Connecting a server](#connecting-a-server)
- [Other machines](#other-machines)
- [GitHub Actions](#github-actions)

## Introduction

`guppi server:tunnel` lets you reach an environment's server over SSH through Cloudflare Tunnel. Then the firewall can close port 22.

## Before you start

- Choose who may sign in with [`guppi access:people`](cloudflare-access.md).
- Install `cloudflared` on your machine.
- Make sure the address you want to use is on a domain already in Cloudflare.
- Make sure the Cloudflare token has the [permissions Cloudflare Tunnel needs](accounts.md#cloudflare-token-permissions). Guppi checks them before it changes anything, and names any that are missing.

## Connecting a server

```bash
guppi server:tunnel ssh.example.com
```

Without the address, Guppi asks for it. Then it works through these steps, in an order that keeps you connected:

1. It reads the server's tunnel token over SSH. If SSH doesn't work yet, for example before [`guppi server:provision`](servers.md#provisioning-a-server), it stops before changing anything in Cloudflare.
2. It finds the tunnel the server already uses, or one Guppi made for the server, or creates one. Projects that share a server share its tunnel. If the server runs a tunnel this Cloudflare account can't see, perhaps another project's in a different account, Guppi asks before replacing it, and refuses without a terminal, since replacing it cuts every address on that tunnel.
3. It asks before it replaces another record at the address.
4. It puts the address behind [Cloudflare Access](cloudflare-access.md), with service tokens allowed so GitHub Actions can reach SSH. The default environment's application is called `SSH` in `guppi.yml`. Other environments get their own name, such as `SSH qa`.
5. Only then it routes the address to SSH on the server, and points the address at the tunnel in Cloudflare DNS, so the address is never open without Access.
6. It connects the server to the tunnel, and waits for Cloudflare to see it.
7. It checks SSH works through the tunnel. Cloudflare Access may open your browser so you can sign in.
8. Only once SSH works, it adds an [SSH alias](servers.md#ssh-aliases). It also sends the server's own address through the tunnel in `~/.ssh/config`, so Guppi and Kamal keep working once port 22 closes.
9. Last, it offers to run [`guppi server:firewall`](servers.md#the-firewall) to close port 22.

If any step fails, port 22 stays open. Running the command again after an interruption finds the tunnel, route, DNS record and Access application it already made, and leaves `cloudflared` running when the server already uses the right token.

`guppi server:tunnel` owns the server's tunnel token. `guppi server:provision` only installs `CLOUDFLARE_TUNNEL_TOKEN` on a server that has no token yet, and never restarts a `cloudflared` that already runs with it, so provisioning through the tunnel keeps its own connection. When `cloudflared` has to restart while it runs, it waits a few seconds, so the SSH session that asked for it can end first.

## Other machines

Each machine that deploys runs `guppi server:tunnel` once, so its `~/.ssh/config` sends the server's address through the tunnel.

## GitHub Actions

GitHub Actions signs in with a Cloudflare Access service token. In a GitHub workflow, pass the token to `cloudflared access ssh` through `TUNNEL_SERVICE_TOKEN_ID` and `TUNNEL_SERVICE_TOKEN_SECRET`, so it stays out of the process list. See [Service tokens](cloudflare-access.md#service-tokens).
