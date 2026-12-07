# Accounts

- [Introduction](#introduction)
- [Choosing an account](#choosing-an-account)
- [Managing accounts](#managing-accounts)
- [Cloudflare token permissions](#cloudflare-token-permissions)

## Introduction

Hetzner and Cloudflare tokens belong to accounts, which Guppi keeps on your machine in `~/.config/guppi/accounts`, readable only by you. The tokens never enter the repository.

## Choosing an account

The first command that needs a token asks which saved account the project uses, or lets you add and name a new one, such as the company it belongs to. It saves the choice in `guppi.yml` under `accounts`, so every machine knows which account to use.

[`guppi doctor`](doctor.md) shows the account each provider uses. If a provider refuses a token, Guppi says which file holds it.

A token in the project's `.env.guppi` wins over its account. See [Secrets](setting-up.md#secrets).

## Managing accounts

| Command | What it does |
|---|---|
| `guppi account:add` | Saves another account |
| `guppi account:forget` | Deletes an account from this machine, asking first unless you pass `--force` |
| `guppi account:list` | Shows the accounts saved on this machine and which one this project uses, without showing the tokens |
| `guppi account:rename` | Renames an account |
| `guppi account:token` | Replaces an account's tokens |
| `guppi account:use` | Switches this project to a different account |

`account:add` takes the provider, `hetzner` or `cloudflare`, then a name for the new account. `account:list` takes neither.

`account:forget`, `account:rename`, `account:token` and `account:use` take the provider, then the account's name. The provider can be left out, because Guppi finds it from the name:

```bash
guppi account:token acme
guppi account:token hetzner acme
```

If both a Hetzner and a Cloudflare account are called `acme`, Guppi asks which you mean. Without a terminal, name the provider too.

An account can be called `hetzner` or `cloudflare` too. Given on its own, such a name means the account, if one has it. Followed by another name, it means the provider.

Without a terminal, `account:add` and `account:token` read each token from the environment variable of the same name, such as `HCLOUD_TOKEN`, so a script can set a machine up.

Forgetting an account doesn't revoke its tokens, so delete them in Hetzner or Cloudflare as well.

## Cloudflare token permissions

One Cloudflare token can do everything Guppi needs. Give it these permissions:

| Permission | Needed for |
|---|---|
| Access: Apps and Policies Edit | [Cloudflare Access](cloudflare-access.md) and [Cloudflare Tunnel](cloudflare-tunnel.md) |
| Cloudflare Tunnel Edit | [Cloudflare Tunnel](cloudflare-tunnel.md) |
| DNS Edit | [Domains](domains.md), [Cloudflare Tunnel](cloudflare-tunnel.md) and [deleting a server](servers.md#deleting-a-server) |
| Single Redirect Edit | [Redirecting www](domains.md#www-and-the-bare-domain) |
| Zone Read | [Domains](domains.md) and [Cloudflare Tunnel](cloudflare-tunnel.md) |
| Zone Settings Edit | [Domains](domains.md) |
