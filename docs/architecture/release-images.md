# Release images (GHCR)

`.github/workflows/release-images.yml` builds the versioned container images and pushes them to GitHub Container Registry (roadmap 9a, "Registry images", and 9b item 1, CI).

**Status: written, never run.** It was written without a way to run GitHub Actions (no `act`, no `actionlint`); it only parses as YAML. Expect to fix things on the first dry run. The action versions are pinned by exact tag (all from 2025, older than two weeks), not by commit SHA; pin the SHAs after the first green run if you want the same guarantee as `laravel.yml`.

## What it builds

Trigger: a pushed tag `v*`, or *Run workflow* by hand (input `dry_run`, default on). One matrix job, one image per entry, `fail-fast` off so one broken image does not hide the rest.

| Image | Dockerfile (context) | Platforms |
|---|---|---|
| `ghcr.io/<owner>/remoment-app` | `docker/frankenphp/Dockerfile` (`docker`) | linux/amd64, linux/arm64 |
| `ghcr.io/<owner>/remoment-analysis` | `docker/analysis/Dockerfile` | **linux/amd64 only** |
| `ghcr.io/<owner>/remoment-structure` | `docker/structure/Dockerfile` | amd64, arm64 |
| `ghcr.io/<owner>/remoment-stems` | `docker/stems/Dockerfile` | amd64, arm64 |
| `ghcr.io/<owner>/remoment-icecast` | `docker/icecast/Dockerfile` | amd64, arm64 |
| `ghcr.io/<owner>/remoment-librespot` | `docker/librespot/Dockerfile` | amd64, arm64 |
| `ghcr.io/<owner>/remoment-beolink` | `docker/beolink/Dockerfile` (`docker`) | amd64, arm64 |

`<owner>` is the repository owner, lowercased. These are the images `docker-compose.prod.yml` builds today as `remoment/<name>:latest`; the third-party images (MariaDB, Redis, Meilisearch, Mosquitto) are pulled as they are.

- **analysis is amd64 only.** Essentia has no aarch64 wheel, and its Dockerfile stops on any other architecture ([audio-analysis.md](audio-analysis.md), "Architectures"). It is built with the default `ESSENTIA_ML=0` (BPM, key, danceability); the large TensorFlow/ML variant is **not** published.
- structure, stems, icecast, librespot and beolink have no architecture guard. Verified on arm64 only for structure and stems (per their docs); amd64 stems and every arm64/amd64 build of the others is **unverified**. armv7 is not built (see roadmap 1a).
- Builds of the arm64 half run under QEMU on an amd64 runner: slow (librespot compiles Rust, stems installs torch). The job allows 6 hours. A native arm64 runner would be the fix if it hurts.

## Tags

For `v1.2.3`: `1.2.3`, `1.2`, `1` and `latest`. A tag with a suffix (`v1.2.3-rc.1`, `v1.2.3-dev`) gets only its full version (`1.2.3-rc.1`), never `latest`, `1.2` or `1`. A hand run that is not on a tag gets `dry-run-<sha>` (only ever built, never pushed). Images also carry the OCI labels from `docker/metadata-action`, which link the package to the repository.

On a tag push the job first checks that the tag equals the `VERSION` file (`v1.0.0` needs `VERSION` to contain `1.0.0`) and fails otherwise. Layers are cached in the GitHub Actions cache (`type=gha`, one scope per image).

## Dry run

*Actions → Release images → Run workflow*, leave `dry_run` on. It builds every image for its platforms and pushes nothing (no login either). With `dry_run` off, a hand run is refused unless the ref is a `v*` tag. Locally, the same single build: `docker buildx build --platform linux/amd64,linux/arm64 -f docker/structure/Dockerfile docker/structure`.

## Before the first real tag

1. Run the dry run and fix what breaks (nothing here has been executed).
2. The repository is public; after the first push, set each `remoment-*` package to **public** visibility in the GitHub package settings (new GHCR packages from a workflow start private), or strangers cannot `docker pull` them.
3. **The app image holds no application code.** `docker/frankenphp/Dockerfile` uses `./docker` as its context and compose mounts the source into `/var/www/html`, so a registry `remoment-app` cannot run on its own. Decide how the code gets in (a `COPY` plus `composer install` and `npm run build` stage with the repository root as context, or keep a code volume) before this image is useful to anyone.
4. Switch `docker-compose.prod.yml` (and the Ansible role, which builds on the host) to `image: ghcr.io/<owner>/remoment-<name>:${REMOMENT_VERSION}` refs. Deliberately not done here.
5. Settle the `latest` and `VERSION` flow in the release steps (the migration squash is the last step before the tag, roadmap 9a).

## CI note: the OpenAPI contract test

`tests/Feature/ApiContractTest.php` is part of the suite that `.github/workflows/laravel.yml` already runs (`./vendor/bin/phpunit` over every test suite), so it needs no separate step and none was added.
