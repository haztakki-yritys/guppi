# Changelog

All notable changes to Guppi are listed here. Versions before 1.0 may include breaking changes.

## 0.2 (unreleased)

### Added

- `guppi accessory:boot` boots a Kamal accessory, such as MySQL, with Guppi's host key checks, and offers to start one that exists but is stopped.
- `guppi db:tunnel` opens an SSH tunnel to an environment's MySQL, MariaDB or PostgreSQL accessory, and prints what a database client needs to connect.
- `guppi server:tunnel` moves SSH behind Cloudflare Tunnel in a safe order. It creates the tunnel, its DNS record and its Access application, checks that SSH works through it, and only then offers to close port 22. It asks before replacing a tunnel that another Cloudflare account made.
- `guppi deploy` boots accessories the server doesn't have yet, and starts stopped ones, so a first deploy with a database works in one command. It finds accessories by their `service` name and on the hosts their `host`, `hosts`, `roles` or `tags` place them on.
- `guppi domain:add` offers to serve `www` too, or to redirect it to the bare domain with a Cloudflare redirect rule.
- `guppi backup:install` offers to back up the volumes the app mounts, remembers the ones you leave out in `backups.files.excluded_volumes`, and warns when a backup could still be running at the server's reboot time.
- `guppi backup:status` says when a volume isn't backed up, and shows the next runs in the project's time zone.
- `guppi doctor` warns when a Laravel app calls `trustHosts()`, which makes Kamal's health check fail.

### Changed

- `guppi doctor` checks that Docker is running as well as installed, and both checks are required.
- `guppi deploy` and `guppi preview:deploy` stop before they start when Docker isn't running.
- `guppi init` no longer names the server. `guppi server:create` asks for the server's name, offering the project's name, so several projects can share one server.
- `guppi server:create` is safe to run again. It finds the server in `guppi.yml` instead of creating another, waits for one that is still starting, and says what was done when the wait is cut short.
- `guppi server:create` needs `server.name` when it can't ask. It labels the server with each project that uses it, and pins the host key of a server it adopts from another project.
- `guppi server:destroy` and `guppi server:firewall` name the other projects on a shared server, and `guppi server:destroy` asks you to confirm that they go too.
- `guppi server:provision` no longer asks for a Cloudflare Tunnel token. It still connects the server when `CLOUDFLARE_TUNNEL_TOKEN` is set, but never replaces a different token or restarts a running cloudflared.
- `guppi backup:destination` explains the two sets of S3 credentials it needs, checks the bucket name before asking for the server credentials, and suggests another name when one is taken. It checks new credentials before saving them, and asks before using a bucket you already have. It saves the destination as soon as the bucket exists, so running it again finishes the job, and offers to delete the unfinished bucket after a failure.
- `guppi backup:destination` and `guppi backup:retention` keep lifecycle rules that Guppi didn't make.
- `guppi domain:add` switches on Cloudflare's proxy for new names only once the server has a certificate, so visitors never see a 525. Names already behind the proxy stay behind it.
- `guppi account:forget`, `guppi account:rename`, `guppi account:token` and `guppi account:use` take an account's name on its own, such as `guppi account:token acme`, and find its provider.
- The Cloudflare API token needs Cloudflare Tunnel Edit and Single Redirect Edit for the new commands.
- The README is shorter, and the full documentation is in `documentation`.

## 0.1

- First release.
