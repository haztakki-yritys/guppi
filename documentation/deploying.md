# Deploying

- [Introduction](#introduction)
- [What Guppi can deploy](#what-guppi-can-deploy)
- [Deploying](#deploying)
- [Accessories](#accessories)
- [Rolling back](#rolling-back)
- [Laravel's trusted hosts](#laravels-trusted-hosts)

## Introduction

Guppi deploys with Kamal. It checks your machine and the server first, so a deploy doesn't fail halfway for a reason Guppi could have spotted.

## What Guppi can deploy

Guppi works with plain HTML sites served by nginx, and with Laravel apps. A project counts as Laravel when `guppi.yml` has a `laravel` section, which `guppi init` adds when it finds `artisan`.

The commands that need Artisan are hidden in other projects. These are `artisan`, `console`, `down`, `queue`, `up` and the [preview](previews.md) commands. `status` and `schedule` leave out the Laravel parts.

## Deploying

```bash
guppi deploy
```

`guppi deploy` deploys the current commit to an environment. Before it starts, it checks that Docker is running, because Kamal builds the image on this machine. Start it with `sudo systemctl start docker`, or open Docker Desktop on a Mac. On a [protected environment](setting-up.md#environments), it then asks you to type the environment's name, unless you pass `--force`.

To choose the environment, see [Commands](commands.md#choosing-an-environment).

## Accessories

Before it deploys, `guppi deploy` checks the accessories in `config/deploy.yml`, such as a database. It boots any the server doesn't have yet, and starts any that are stopped. So a first deploy with a database works in one command. When an accessory keeps restarting or is paused, Guppi warns you and deploys anyway.

Guppi looks for each accessory on the hosts Kamal puts it on, whether you name them with `host` or `hosts`, or place it with `roles` or `tags`. It finds the container by the accessory's `service` name, or by Kamal's own name for it, such as `app-mysql`.

To boot an accessory by hand, name it:

```bash
guppi accessory:boot mysql
```

`guppi accessory:boot` checks the server's [host key](servers.md#host-keys) first. On a protected environment, it asks you to type the environment's name, unless you pass `--force`.

Kamal doesn't boot an accessory whose container already exists, even a stopped one. When that's so, Guppi says there was nothing to boot, or offers to start the stopped container instead. Without a terminal, it starts it.

## Rolling back

```bash
guppi rollback
```

`guppi rollback` goes back to an earlier release, chosen from a list, even when the current one has crashed. Pass a version to skip the list.

## Laravel's trusted hosts

Kamal's proxy checks `/up` using the container's own address as the host. When `bootstrap/app.php` calls `trustHosts()`, Laravel refuses that address with a 400, so the deploy never goes live.

Let `/up` through, such as with your own middleware that extends Laravel's `TrustHosts` and skips the check for `/up`. [`guppi doctor`](doctor.md) warns you when `bootstrap/app.php` calls `trustHosts()`.
