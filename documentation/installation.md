# Installation

- [Introduction](#introduction)
- [Requirements](#requirements)
- [Installing Guppi](#installing-guppi)
- [Updating Guppi](#updating-guppi)
- [Versions](#versions)
- [Next steps](#next-steps)

## Introduction

Guppi is a single file that runs on your own machine. This page covers what it needs, how to install it and how to keep it up to date.

## Requirements

- `age` and `zstd`, for restoring backups
- Docker, installed and running, because Kamal builds the image on this machine
- git, SSH and `ssh-keygen`
- The GitHub CLI, `gh`, signed in to an account that can read the repository, for installing and updating
- Kamal 2.12 or newer, the version Guppi is tested with
- PHP 8.5

Start Docker with `sudo systemctl start docker` on Linux, or open Docker Desktop on a Mac. [`guppi doctor`](doctor.md) checks that `age`, Docker, git, Kamal, SSH, `ssh-keygen` and `zstd` are there. It doesn't check the GitHub CLI or Kamal's version.

## Installing Guppi

Releases are published on GitHub as a single file. Download the latest one with the GitHub CLI:

```bash
gh release download --repo haztakki-yritys/guppi --pattern guppi --dir ~/.local/bin --clobber && chmod +x ~/.local/bin/guppi
```

Make sure `~/.local/bin` is on your `PATH`, which macOS doesn't do for you.

## Updating Guppi

```bash
guppi update
```

`guppi update` downloads the latest release, checks it against its published checksum and swaps it in, so a failed download never breaks Guppi. When Guppi runs from a git checkout instead, `guppi update` pulls the latest code and runs `composer install`.

[`guppi doctor`](doctor.md) tells you whether Guppi is up to date.

## Versions

Guppi's versions are `MAJOR.MINOR`, such as `v1.2`. The major number goes up when an upgrade needs a change to `guppi.yml` or to how a command is run. The minor number goes up for everything else.

## Next steps

1. Run [`guppi init`](setting-up.md) in your project's folder.
2. Create a server with [`guppi server:create`](servers.md#creating-a-server).
3. Provision it with [`guppi server:provision`](servers.md#provisioning-a-server).
4. [Deploy](deploying.md).
