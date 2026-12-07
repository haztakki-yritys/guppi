# Cloudflare Access

- [Introduction](#introduction)
- [Settings](#settings)
- [Choosing who may sign in](#choosing-who-may-sign-in)
- [Adding and removing addresses](#adding-and-removing-addresses)
- [Applying the settings](#applying-the-settings)
- [Service tokens](#service-tokens)

## Introduction

Cloudflare Access asks people to sign in before they can open an address, such as an admin area, previews or SSH. Guppi keeps the settings in `guppi.yml` and makes Cloudflare match them. The Cloudflare token needs the Access permission listed in [Cloudflare token permissions](accounts.md#cloudflare-token-permissions).

## Settings

```yaml
access:
  emails: []
  email_domains: [example.com]
  session_duration: 24h
  applications:
    Admin: example.com/admin
    Previews: '*-preview.example.com'
    SSH:
      domain: ssh.example.com
      service_tokens: true
```

- `applications` lists each address behind Cloudflare Access, under a short name.
- `email_domains` lists the email domains whose addresses may sign in.
- `emails` lists the email addresses that may sign in.
- `session_duration` is how long a sign-in lasts before Cloudflare asks again, such as `30m` or `24h`. It defaults to `24h`.

`guppi access` lists the addresses behind Cloudflare Access and who may open them.

## Choosing who may sign in

```bash
guppi access:people --domain=example.com
```

`guppi access:people` asks who may sign in, or takes these options:

- `--domain` lets every address at an email domain sign in.
- `--email` lets an email address sign in.
- `--remove-domain` stops an email domain signing in.
- `--remove-email` stops an email address signing in.

## Adding and removing addresses

```bash
guppi access:add Admin example.com/admin
guppi access:remove Admin
```

`guppi access:add` takes a short name and the address to protect. `guppi access:remove` takes the name the address was added with.

## Applying the settings

```bash
guppi access:apply
```

`guppi access:add`, `access:people` and `access:remove` only change `guppi.yml`. `guppi access:apply` makes Cloudflare match it. It asks for the Cloudflare API token and account ID the first time, and only updates an application when its address or policies changed.

Guppi names everything it creates `Guppi · <project name> ·`, and only touches its own project's applications.

## Service tokens

`service_tokens: true`, which `guppi access:add --service-tokens` sets, also lets any Cloudflare Access service token in. This is how GitHub Actions reaches SSH through the [tunnel](cloudflare-tunnel.md). [`guppi server:tunnel`](cloudflare-tunnel.md) sets it for the address it adds, called `SSH` for the default environment and `SSH <environment>`, such as `SSH qa`, for the others.

In a GitHub workflow, pass the token to `cloudflared access ssh` through `TUNNEL_SERVICE_TOKEN_ID` and `TUNNEL_SERVICE_TOKEN_SECRET`, so it stays out of the process list.
