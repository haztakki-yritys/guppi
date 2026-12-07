# Commands

- [Introduction](#introduction)
- [Choosing an environment](#choosing-an-environment)
- [Protected environments](#protected-environments)
- [Everyday commands](#everyday-commands)
- [Running Artisan](#running-artisan)
- [Maintenance mode](#maintenance-mode)
- [Outside a project](#outside-a-project)
- [All commands](#all-commands)

## Introduction

This page covers the commands you use every day, and the rules every command follows. Run `guppi list` to see them all, or `guppi help <command>` for a command's options.

## Choosing an environment

Every command that works on an environment takes `--environment` or `-e`:

```bash
guppi logs -e qa
```

Without it, Guppi asks when there are several environments, or uses the [default](setting-up.md#the-guppiyml-file) when it can't ask.

## Protected environments

On a [protected environment](setting-up.md#environments), commands that change something ask you to type its name first. Pass `--force` to skip that.

## Everyday commands

| Command | What it does |
|---|---|
| `guppi access` | Lists the addresses behind [Cloudflare Access](cloudflare-access.md) and who may open them |
| `guppi artisan …` | Runs any Artisan command, such as `guppi artisan -e qa migrate:status` |
| `guppi ci:environment <branch>` | Prints the environment a branch deploys to, or nothing when it deploys nowhere, for GitHub Actions |
| `guppi console` | Opens Tinker |
| `guppi deploy` | [Deploys](deploying.md) the current commit |
| `guppi doctor` | [Checks](doctor.md) that your machine and the project are ready, whether Guppi is up to date, and which accounts the project uses |
| `guppi down` | Puts the app into maintenance mode and prints a link that still lets you in |
| `guppi logs [role]` | Reads the logs, with `--follow`, `--grep`, `--lines` and `--since` |
| `guppi queue` | Shows each queue and the latest failed jobs |
| `guppi rollback [version]` | [Goes back](deploying.md#rolling-back) to an earlier release |
| `guppi schedule` | Lists the Laravel tasks and server timers, and when they next run |
| `guppi shell [role]` | Opens a shell in a container |
| `guppi status` | Shows each role, the server's disk, memory and load, and the queues |
| `guppi up` | Brings the app out of maintenance mode |

## Running Artisan

For `guppi artisan`, only options before the Artisan command are Guppi's. So this passes both `--force` and `--env=testing` on to Artisan:

```bash
guppi artisan migrate --force --env=testing
```

## Maintenance mode

`guppi down` only takes every container offline when the app uses Laravel's cache maintenance driver. Set `APP_MAINTENANCE_DRIVER=cache` and `APP_MAINTENANCE_STORE=redis`.

## Outside a project

Outside a project, `guppi list` shows only the commands that work there, such as `init`, `doctor`, `update` and the account commands.

## All commands

| Commands | Covered in |
|---|---|
| `access`, `access:add`, `access:apply`, `access:people`, `access:remove` | [Cloudflare Access](cloudflare-access.md) |
| `accessory:boot`, `deploy`, `rollback` | [Deploying](deploying.md) |
| `account:add`, `account:forget`, `account:list`, `account:rename`, `account:token`, `account:use` | [Accounts](accounts.md) |
| `artisan`, `ci:environment`, `console`, `down`, `logs`, `queue`, `schedule`, `shell`, `status`, `up` | [Everyday commands](#everyday-commands) |
| `backup:alerts`, `backup:destination`, `backup:install`, `backup:key`, `backup:list`, `backup:restore`, `backup:retention`, `backup:run`, `backup:status`, `backup:verify` | [Backups](backups.md) |
| `db:tunnel` | [Databases](databases.md) |
| `doctor` | [Doctor](doctor.md) |
| `domain:add` | [Domains](domains.md) |
| `environment:add`, `init` | [Setting up a project](setting-up.md) |
| `preview:deploy`, `preview:destroy`, `preview:list`, `preview:prune` | [Previews](previews.md) |
| `server:create`, `server:destroy`, `server:firewall`, `server:provision`, `ssh:alias` | [Servers](servers.md) |
| `server:tunnel` | [Cloudflare Tunnel](cloudflare-tunnel.md) |
| `update` | [Installation](installation.md#updating-guppi) |
