# Contributing

- [Introduction](#introduction)
- [Setting up](#setting-up)
- [Checks](#checks)
- [Using a checkout as `guppi`](#using-a-checkout-as-guppi)
- [Writing docs](#writing-docs)
- [Releasing](#releasing)
- [Security](#security)

## Introduction

This page covers working on Guppi itself, from setting up to the checks to run and how releases are made.

## Setting up

```bash
git clone https://github.com/haztakki-yritys/guppi.git
cd guppi
composer install
```

## Checks

Run both before opening a pull request:

```bash
composer test
composer format
```

- `composer format` fixes code style with Pint. `composer format:check` only reports it.
- `composer test` runs the Pest suite.

## Using a checkout as `guppi`

To use a checkout as your `guppi`, link it onto your `PATH`:

```bash
ln -s "$PWD/guppi" ~/.local/bin/guppi
```

`guppi update` then pulls the latest code and runs `composer install`.

## Writing docs

The docs live in `documentation/`. Keep each page short and about one thing, link to other pages rather than repeating them, and make sure every command and option they mention exists.

## Releasing

Pushing a version tag, such as `v1.2`, builds Guppi into one file and publishes it with its checksum. See [Versions](installation.md#versions) for how to number it.

## Security

Please don't open an issue for a security vulnerability. See [SECURITY.md](../SECURITY.md).
