# Setting up a project

- [Introduction](#introduction)
- [Running `guppi init`](#running-guppi-init)
- [The `guppi.yml` file](#the-guppiyml-file)
- [Environments](#environments)
- [Adding an environment](#adding-an-environment)
- [Your own settings](#your-own-settings)
- [Secrets](#secrets)

## Introduction

Each project keeps its settings in a `guppi.yml` file in its folder. This page covers creating it, the settings it holds and how to add environments.

## Running `guppi init`

Run `guppi init` in the project's folder:

```bash
guppi init
```

It asks for the project's name, or takes `--name`. The Kamal deploy file it writes names the service and image after it, and so does [Cloudflare Access](cloudflare-access.md).

`guppi init` creates a `guppi.yml` with the project's name, one protected `production` environment deployed from the branch the repository is on, and the server's user, `guppi`. It doesn't name the server. [`guppi server:create`](servers.md#creating-a-server) asks for that.

When the project has no `config/deploy.yml`, it writes one that uses a registry on your own machine, so no registry account is needed. A folder with an `index.html` and no `Dockerfile` also gets a Dockerfile that serves it with nginx. When it finds `artisan`, it adds a `laravel` section, which makes it a [Laravel project](deploying.md#what-guppi-can-deploy).

It starts a git repository when there isn't one, because Kamal labels each release with a commit, and keeps `.env.guppi` out of git. Last, it asks which [Hetzner account](accounts.md) the project uses.

## The `guppi.yml` file

Shape `guppi.yml` to fit, such as this:

```yaml
name: example
timezone: Europe/Helsinki
default: qa

environments:
  production:
    protected: true
    branch: master
  qa:
    destination: qa
    branch: [qa, release/*]

laravel:
  role: web
  queues: [default, images]
```

- `default` is the environment Guppi uses when you don't choose one.
- `environments` lists each environment. See [Environments](#environments).
- `laravel.queues` lists the queues to report on. It defaults to `default`.
- `laravel.role` is the Kamal role that Artisan runs in. It defaults to `web`.
- `name` names the project. Cloudflare Access, backup key files and the server's label in Hetzner Cloud are named after it, and so are Kamal's service and image when `guppi init` writes the deploy file. Changing it later leaves Kamal's names as they are. It defaults to the project's folder name.
- `timezone` is the time zone Guppi shows times in. It defaults to UTC. You can set [your own](#your-own-settings), which wins over the project's.

Other settings have their own pages:

- `access`, in [Cloudflare Access](cloudflare-access.md)
- `accounts`, in [Accounts](accounts.md)
- `backups`, in [Backups](backups.md)
- `previews`, in [Previews](previews.md)
- `server`, in [Servers](servers.md#server-settings)

Guppi keeps your comments and layout when it changes `guppi.yml`, and only rewrites the settings that changed. When a change is too unusual to make that way, such as one inside an anchor, it writes the whole file again and says so.

## Environments

Each environment under `environments` takes these settings:

- `branch` lists the branches that deploy to the environment when pushed. Wildcards such as `release/*` work. When two environments match a branch, the first one listed wins.
- `destination` is the Kamal destination, so `qa` uses `config/deploy.qa.yml`. Leave it out for `config/deploy.yml`.
- `protected` makes Guppi ask you to type the environment's name before it changes anything there.

How commands choose an environment, and how `--force` works on a protected one, is covered in [Commands](commands.md#choosing-an-environment).

## Adding an environment

`guppi environment:add` adds another environment, such as `qa`, without editing YAML:

```bash
guppi environment:add qa --branch=qa --domain=qa.example.com
```

It asks for its name, the branches that deploy to it and whether it's protected, or takes `--branch`, `--domain` and `--protected`.

Then it writes `config/deploy.qa.yml` with its own service name, volumes and accessory hosts. So it gets its own containers, files and database on the shared server. It copies `.kamal/secrets` to `.kamal/secrets.qa`, because Kamal reads only that file and `.kamal/secrets-common` for a destination. Change anything QA shouldn't share with production.

Last, it runs [`guppi domain:add`](domains.md) for its domain. When `deploy.yml` has accessories, such as MySQL, it reminds you to give the new environment's copies their own ports.

## Your own settings

You can set your own `timezone` in `~/.config/guppi/config.yml`. It wins over the project's. Guppi uses `$XDG_CONFIG_HOME/guppi` instead of `~/.config/guppi` when that variable is set.

## Secrets

Secrets, such as backup keys, go in the project's `.env.guppi`. Guppi adds it to `.gitignore` whenever it saves a secret there.

A token in `.env.guppi` wins over the project's [account](accounts.md). Your shell is only used for a secret that neither has.
