# Domains

- [Introduction](#introduction)
- [Adding a domain](#adding-a-domain)
- [www and the bare domain](#www-and-the-bare-domain)
- [Cloudflare's proxy](#cloudflares-proxy)

## Introduction

`guppi domain:add` puts domains on an environment. It points them at the server through Cloudflare and serves them over HTTPS. It asks for a Cloudflare API token the first time. See [Cloudflare token permissions](accounts.md#cloudflare-token-permissions) for what the token needs.

## Adding a domain

```bash
guppi domain:add sample.example.com
```

It takes one or more domains, or asks for them. Then it does four things:

1. It points each domain at the server in Cloudflare DNS, with IPv6 too when Guppi can find the server in Hetzner. Any other A, AAAA or CNAME record at the name is listed, and replaced only once you agree. A name Cloudflare already proxies stays proxied, and a new name starts DNS only. For a name that stays proxied, Guppi checks the domain's SSL/TLS mode straight away, since Flexible would loop and the server could never get a certificate. Without a terminal it only warns.
2. It adds the domains to the proxy in the environment's Kamal deploy file with `ssl: true`, keeping the file's comments. When the file uses ERB, Guppi shows what to add instead. It warns when another environment would inherit these domains from `deploy.yml`.
3. It offers to deploy, then visits the site so Kamal's proxy gets a Let's Encrypt certificate.
4. It offers to send visitors through [Cloudflare's proxy](#cloudflares-proxy).

## www and the bare domain

When you add a bare domain, such as `example.com`, Guppi checks `www.example.com` in Cloudflare and shows its records. It does this even when you give the domain on the command line. Then you choose to:

- leave www as it is,
- redirect www to the bare domain,
- serve the site on www too.

Without a terminal, Guppi leaves www as it is. When www already has records, it says to run `guppi domain:add www.example.com` to serve the site there too.

The redirect is a Cloudflare redirect rule. It sends a 301 to the same address on the bare domain, before the request reaches any server. Guppi creates the rule before it changes any DNS records, then sends www through Cloudflare's proxy so the rule applies. It needs Single Redirect Edit on the token, and if the token lacks it, Guppi says so before changing anything in DNS.

## Cloudflare's proxy

A new name starts DNS only, and Guppi only offers Cloudflare's proxy once the server has a certificate, which it checks by connecting straight to the server. That way visitors never see a 525 error.

A name Cloudflare already proxies keeps the proxy, even when it moves to a new server. A server behind [`guppi server:firewall`](servers.md#the-firewall) only lets Cloudflare reach ports 80 and 443, so taking the name out of the proxy would cut it off. Guppi checks such a name through Cloudflare instead, and waits while Cloudflare answers with a 52x error.

If you don't deploy straight away, Guppi names the domains left DNS only. Run `guppi deploy`, then `guppi domain:add` again with those domains to check HTTPS and switch the proxy on.

If the domain's SSL/TLS mode would loop, Guppi asks before changing it to Full (strict), since that applies to every site on the domain.

Once Cloudflare proxies the domains, close the web ports to everyone else with [`guppi server:firewall`](servers.md#the-firewall).
