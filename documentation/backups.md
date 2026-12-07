# Backups

- [Introduction](#introduction)
- [Settings](#settings)
- [Setting up backups](#setting-up-backups)
- [Destinations](#destinations)
- [Retention](#retention)
- [Schedules](#schedules)
- [Alerts](#alerts)
- [Restoring](#restoring)
- [Files backups](#files-backups)
- [Commands](#commands)

## Introduction

The server dumps the database hourly and archives the volumes daily. It compresses and encrypts each backup with `age` and uploads it to every destination. The server only holds the public key, so it can't read its own backups.

Restoring a backup on your machine needs `age` and `zstd`. Verifying a database backup needs Docker.

## Settings

```yaml
backups:
  environment: production
  database:
    accessory: mysql
    schedule: hourly
  files:
    volumes: [app-storage]
    excluded_volumes: [app-cache]
    schedule: '*-*-* 03:00:00'
  retention:
    hourly: 2
    daily: 14
    monthly: 365
  keep_on_server: 3
  alerts: [ops@example.com]
  verify_tables: [users, orders]
  destinations:
    germany:
      endpoint: https://fsn1.your-objectstorage.com
      region: fsn1
      bucket: app-backups
      hetzner_project: 1234567
```

- `alerts` lists who gets an email when a backup fails. See [Alerts](#alerts).
- `database.accessory` is the Kamal accessory that holds the database. It defaults to `mysql`.
- `database.schedule` is when the database is backed up. It defaults to `hourly`.
- `destinations` lists where backups are stored. See [Destinations](#destinations).
- `environment` is the environment that is backed up.
- `files.excluded_volumes` lists volumes the app mounts that you chose not to back up, so Guppi stops offering them.
- `files.schedule` is when the volumes are backed up. It defaults to `*-*-* 03:00:00`.
- `files.volumes` lists the volumes to back up.
- `keep_on_server` is how many of the latest backups the server keeps itself. It defaults to 3.
- `retention` sets how many days each kind of backup is kept. See [Retention](#retention).
- `verify_tables` lists the tables whose rows `guppi backup:verify` counts.

## Setting up backups

1. Run `guppi backup:key` to create the encryption key. Store a copy of the private key somewhere safe.
2. Run `guppi backup:destination germany` to add a [destination](#destinations) and create its bucket.
3. Run `guppi backup:retention` if you want to change how long backups are [kept](#retention).
4. Run `guppi backup:alerts ops@example.com` to choose who hears about [failed backups](#alerts).
5. Run `guppi backup:install` to install the backup script, its settings and its timers on the server.

`guppi backup:install` asks which environment to back up the first time. When the app mounts a volume in `config/deploy.yml`, or the destination's deploy file, that isn't backed up yet, it asks which volumes to back up. It saves your choice under `backups.files.volumes`, and the volumes you leave out under `backups.files.excluded_volumes`, so it doesn't offer them ticked again. Choosing none asks before it turns files backups off. When ERB in a deploy file makes the volumes, Guppi can't tell which they are, so it doesn't offer any. Run `guppi backup:install` again whenever you change the backup settings.

`guppi backup:key` keeps older keys, so older backups still restore. Pass `--path` to choose where it saves the private key, and `--force` to replace the key without being asked.

## Destinations

Each destination needs two sets of S3 credentials. Make them in the Hetzner Console, in the project for your backups, under Security, then S3 credentials. Name them after what they do, such as `example-backups-admin` and `example-backups-server`. Hetzner shows each secret key once.

- The bucket admin credentials manage the bucket. They stay in your `.env.guppi`.
- The server credentials go to the server. Guppi limits them to adding backups, never deleting them.

The two sets must have different access keys.

```bash
guppi backup:destination germany --region=fsn1 --bucket=example-backups
```

`guppi backup:destination` asks for the bucket name, or takes it from `--bucket`. It checks the credentials and the bucket name before it creates anything, and only saves new credentials once they work, so a typo never replaces working ones. If the name is taken, it asks for another and suggests one.

A bucket of yours that already has the name is only used if it has object lock and you say so. Without a terminal, pass `--reuse-bucket`. Guppi then sets its retention and adds its own lifecycle rules, keeping any others. A bucket that already holds Guppi's rules belongs to another destination or project, so Guppi refuses it, because each sets the retention for everything in the bucket.

The destination is saved to `guppi.yml` as soon as its bucket exists. If a later step fails, run the same command again to finish. Or let Guppi delete the new bucket, with any versions and delete markers in it, and put `guppi.yml` back as it was.

For Hetzner, Guppi adds a bucket policy that stops the server credentials deleting backups or changing the bucket's rules, and then checks that the policy works. The server credentials also can't put legal holds on backups. The policy needs `hetzner_project`, the ID in the Hetzner Console address of the project that holds the server credentials. Pass it with `--hetzner-project`, or Guppi asks.

Credentials you replace stay limited. The server keeps using the old server credentials until `guppi backup:install` gives it the new ones, so only delete the old credentials in the Hetzner Console after that. Guppi reminds you once the new destination works.

For other S3 providers, pass `--endpoint`, and `--path-style` if they need path-style addresses. Guppi saves that as `path_style: true` on the destination.

## Retention

The database's first backup each day is also kept as a daily copy, and the first each month as a monthly one. `guppi backup:retention` changes how many days each is kept, and applies it to every bucket. It asks for each, or takes them from `--hourly`, `--daily` and `--monthly`.

Each copy is locked in compliance mode for as long as it is kept, so nobody can delete it early, not even you. A bucket has to be created with object lock, so Guppi refuses a bucket without it. Lifecycle rules on each bucket remove a copy once its time is up. Guppi only replaces its own rules, so any others on the bucket stay. Changing the retention only affects new backups.

The bucket policy also stops the server credentials locking a backup for longer than the longest retention, so leaked credentials can't lock backups for years. Changing the retention moves that limit. When you shorten it, the limit stays at the old length until the server uses the new retention, because the server keeps its old locks until `guppi backup:install`.

## Schedules

Schedules are systemd calendar times on a server that runs in UTC, such as `*-*-* 03:00:00`. A schedule can name a time zone, such as `*-*-* 04:00:00 Europe/London`.

The server restarts at `server.reboot_time` when updates need it, and that time is always UTC. So `guppi backup:install` warns when a backup could still be running then. That is when a backup starts within the hour before the restart, or earlier when the last one took longer than that. A backup that runs every hour or more often gets no warning, because a run the restart stops is simply made again the next hour.

`guppi backup:status` shows when the next backups run, in the project's [time zone](setting-up.md#the-guppiyml-file). It also says when the app mounts a volume that isn't backed up or excluded.

## Alerts

When a backup fails, or only reaches some destinations, everyone in `alerts` gets an email. `guppi backup:alerts` asks for the SMTP server to send it through the first time, and `--none` turns the emails off.

Set these secrets for the emails:

- `ALERT_FROM`
- `ALERT_SMTP_PASSWORD`
- `ALERT_SMTP_URL`
- `ALERT_SMTP_USERNAME`

To hear about backups that don't run at all, add `BACKUP_HEARTBEAT_URL` for database backups and `BACKUP_FILES_HEARTBEAT_URL` for files backups.

## Restoring

```bash
guppi backup:restore -e qa
```

`guppi backup:restore` checks a backup is whole, then restores it into an environment. It restores the latest backup unless you pass `--backup`, and reads from the destination you choose with `--destination`.

Restores always read the first version of a backup, so a file written over it later can't take its place. They ignore any file not named like a backup.

A database restore keeps a copy of the target database on the server in `/var/lib/guppi/before-restore`, then empties it and imports the backup.

Restoring into a protected environment also needs `--into-protected`. Without a terminal, it needs `--backup` too, because anyone with the server credentials could add a backup that looks real.

`guppi backup:verify` proves a database backup works. It restores the latest backup into a throwaway MySQL on your machine that keeps its tables in memory, and counts the rows in `verify_tables`. Pass `--backup` to check another backup, and `--destination` to read from another destination.

## Files backups

Files backups work the same way. Name what you want after the command, such as `guppi backup:verify files`. Leave it out and Guppi asks, or uses the database when it can't ask.

`guppi backup:verify files` downloads the newest files backup, decrypts it and reads it to its end. Then it says how many files it holds and from which volumes.

`guppi backup:restore files -e qa` stops the app and saves each volume to `/var/lib/guppi/before-restore` on the server. Then it replaces the volume's files and starts the app again, even when the restore fails.

An environment other than the backups environment gets the volume [`guppi environment:add`](setting-up.md#adding-an-environment) made for it, such as `app-storage-qa`. Guppi never guesses its way into production's volume, so name another with `--into-volume`. Choose which volumes to restore with `--volume`.

Restoring files into a protected environment follows the database rules. It needs `--into-protected`, and `--backup` when there's no terminal.

## Commands

| Command | What it does |
|---|---|
| `guppi backup:alerts <emails>` | Chooses who gets an email when a backup fails |
| `guppi backup:destination <name>` | Adds or changes a destination and its credentials, creates the bucket with object lock, and limits the server credentials |
| `guppi backup:install` | Installs or updates the backup script, its settings and its timers on the server, and keeps the server credentials' lock limit long enough for what the server uploads |
| `guppi backup:key` | Creates the encryption key |
| `guppi backup:list [what]` | Lists the backups in a destination, only the database or files ones when you name them, with `--destination` and `--limit` |
| `guppi backup:restore` | Restores a database or files backup into an environment |
| `guppi backup:retention` | Changes how long backups are kept, and applies it to every bucket |
| `guppi backup:run [files]` | Backs up the database, or the files, now |
| `guppi backup:status` | Shows how the latest backups went and when the next ones run |
| `guppi backup:verify` | Proves a backup works, by restoring it into a throwaway MySQL or reading files to the end |
