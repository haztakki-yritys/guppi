# Databases

- [Introduction](#introduction)
- [Opening a tunnel](#opening-a-tunnel)
- [Choosing the database](#choosing-the-database)
- [Keeping the same port](#keeping-the-same-port)

## Introduction

`guppi db:tunnel` opens an SSH tunnel to an environment's database, so you can use a client such as TablePlus on your machine. The database doesn't need a published port. It works with MySQL, MariaDB and PostgreSQL.

## Opening a tunnel

```bash
guppi db:tunnel
```

Guppi prints the host, port, user and database for your client. Connect to `127.0.0.1` on that port with a plain MySQL or PostgreSQL connection. The client needs no SSH settings.

Guppi doesn't print the password. It says which Kamal secret holds it, such as `MYSQL_PASSWORD` in `.kamal/secrets`. For a secret listed as `MYSQL_PASSWORD:DB_PASSWORD` in the accessory's `env`, that's `DB_PASSWORD`, and the file is whichever of `.kamal/secrets-common` and the environment's own secrets file sets it. When the password isn't a Kamal secret, Guppi names the container's variable instead.

The tunnel stays open until you press Ctrl+C.

On a protected environment, Guppi asks you to type the environment's name, unless you pass `--force`.

## Choosing the database

Guppi uses the accessory in `backups.database.accessory`, which is `mysql` unless you've changed it. Name another after the command:

```bash
guppi db:tunnel postgres
```

Choose the environment with `--environment`, or a preview's database with `--environment=preview:<name>`.

## Keeping the same port

Guppi picks a free port each time. Pass `--port` to keep a saved connection working:

```bash
guppi db:tunnel --port=13306
```
