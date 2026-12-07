# Previews

- [Introduction](#introduction)
- [Settings](#settings)
- [The preview deploy file](#the-preview-deploy-file)
- [Commands](#commands)
- [Working on a preview](#working-on-a-preview)

## Introduction

A preview is a copy of a Laravel app, deployed from your working copy, with its own address. It runs on the `base` environment's server and uses its MySQL and Redis, so the base can't be a protected environment. Each preview has a database and Redis prefix of its own.

## Settings

```yaml
previews:
  base: qa
  host: '{name}-preview.example.com'
  reverb_host: '{name}-preview-reverb.example.com'
  seeder: DevelopmentSeeder
```

- `base` is the environment whose server and services previews use.
- `destination` is the Kamal destination for previews. It defaults to `preview`.
- `host` is each preview's address, with `{name}` replaced by the preview's name.
- `mysql_accessory` is the base environment's MySQL accessory, where each preview gets its database. It defaults to `mysql`.
- `reverb_host` is each preview's Reverb address, in the same way.
- `seeder` is the seeder a new preview runs.

## The preview deploy file

Guppi passes the preview's settings to Kamal as environment variables, which the project's `config/deploy.preview.yml` reads:

- `GUPPI_PREVIEW_DATABASE`
- `GUPPI_PREVIEW_HOST`
- `GUPPI_PREVIEW_NAME`
- `GUPPI_PREVIEW_REDIS_PREFIX`
- `GUPPI_PREVIEW_REVERB_HOST`
- `GUPPI_PREVIEW_VOLUME`

Label its containers with `guppi-preview` so Guppi can find them.

## Commands

| Command | What it does |
|---|---|
| `guppi preview:deploy <name>` | Creates or updates a preview, including changes you have not committed. A new preview runs the `seeder` |
| `guppi preview:destroy <name>` | Removes a preview with its containers, database and files |
| `guppi preview:list` | Lists the previews on the server |
| `guppi preview:prune` | Removes previews that have not been deployed for 14 days, or the number of days you pass with `--days` |

Like [`guppi deploy`](deploying.md#deploying), `guppi preview:deploy` checks that Docker is running before it starts.

## Working on a preview

Other commands work on a preview with `-e preview:<name>`:

```bash
guppi logs -e preview:pr-12
```
