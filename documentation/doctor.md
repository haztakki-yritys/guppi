# Doctor

- [Introduction](#introduction)
- [Your machine](#your-machine)
- [Your project](#your-project)

## Introduction

`guppi doctor` checks that your machine and the project are ready for Guppi:

```bash
guppi doctor
```

It fails when a required check fails. Optional checks and warnings don't make it fail.

## Your machine

Doctor checks that:

- Docker is installed and running, because Kamal builds the image on this machine,
- git, Kamal, SSH and `ssh-keygen` are installed,
- Guppi is up to date.

It also checks, as optional, that `age` and `zstd` are installed, for [restoring backups](backups.md#restoring).

When Docker isn't running, doctor says how to start it. Start it with `sudo systemctl start docker` on Linux, or open Docker Desktop on a Mac. When Docker isn't installed at all, doctor leaves out the running check.

## Your project

Inside a project, doctor also checks that:

- `.env.guppi` is kept out of git,
- each environment can be reached and runs Docker,
- each environment's Kamal deploy file exists, such as `config/deploy.qa.yml`,
- Kamal's `config/deploy.yml` exists,
- Kamal's health check can reach `/up`.

For a Laravel app, the last check warns when `bootstrap/app.php` calls `trustHosts()`, because then the deploy never goes live. It's only a warning. See [Laravel's trusted hosts](deploying.md#laravels-trusted-hosts).

Last, it shows which [Hetzner and Cloudflare accounts](accounts.md) the project uses.

Outside a project, doctor tells you to run [`guppi init`](setting-up.md#running-guppi-init).
