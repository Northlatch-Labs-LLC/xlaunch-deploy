# Operations

What running a selling-mode instance involves, and the things to know before real customers
arrive. Everything here was learned on the reference instance, not assumed.

> **Live Production Topology (updated 2026-12-05):** The OVH host was evacuated on 2026-11-24.
> `gridframes.app` (this PaaS) and the downstream Xlaunch / Synapse / Weir services now run on
> **`slvdev` (`100.80.196.5` over Tailscale, user `gridframe`)** using OrbStack Docker,
> `xlaunch-proxy` (`traefik:v3.6` on `127.0.0.1:443`), and Cloudflare Tunnel `0bbf2cf2-ba43-455d-bb5d-1fc9d7012813`.
> Passages below mentioning OVH describe the retired OVH-era host architecture kept as reference
> until multi-node provisioning is re-established on current hardware.

## Machines host: the storage decision, recorded

The host's two NVMe disks are a RAID1 pair that carries the OS, the platform and the ZFS pool;
there is no spare partition. The plan's preference — a dedicated partition — needs an OVH
reinstall or a second disk. The decision taken on 25 September 2026: **run the pool as a bounded
loop-backed ZFS volume (400 GB) inside the RAID1**, sellable disk capped at 330 GB, and treat a
real partition as scheduled work, not an emergency:

- Migrate when allocated disk passes **60% of the pool** (the finance page's capacity gauge shows
  it), or when the second host arrives — whichever first. The second host installs to a real
  partition from the start, and machines move with `incus move`.
- Off-host backups (Phase 9) are what make this safe: a pool that lives in a file is recoverable
  from its backups. Keep the nightly local dumps running until then.

## Off-host backups: the exact paste steps

The platform speaks plain S3. The operator creates a bucket and S3 keys at their provider, then:

1. **Settings → S3 Storages → +**: paste the endpoint, region, bucket, access key and secret.
   Test the connection. For OVH: Public Cloud → Object Storage → create a bucket (any region near
   the host), then Project → Users → + user, and from the user's "..." menu create **S3
   credentials** — that yields the access and secret keys. (The OVH API key in the local vault is
   stale: it signs as invalid on every endpoint, so this is a panel task.)
2. **Databases → the platform's Postgres → Scheduled backups → +**: store it on that S3 storage,
   daily, keep 14.
3. **Machine backups (Phase 9)** export every VM through the same storage; the artisan command
   reads the first S3 storage on the instance.
4. Restore one dump into a scratch database and confirm row counts. A backup that has never been
   restored is a hope, not a backup.

Everything else about the machines host is live as of the same date: Incus 7.4 (Zabbly stable —
the Ubuntu 6.0 package cannot create per-project networks), one ZFS pool, a platform client
certificate trusted by the host, `core.https_address` on the Docker bridge gateway only, and
`/usr/local/sbin/gf-tenant-firewall.sh` on cron fencing every `gf-team-*` bridge (DHCP and DNS in,
egress out through NAT, no tenant-to-tenant, no platform ports, no outbound mail, SSH from the
platform only). The golden image `gf-ubuntu-24.04` carries Docker and sshd and is rebuilt monthly
by `scripts/machines/build-golden-image.sh`; `scripts/machines/host-check.sh` proves a machine end
to end in a throwaway project.

## Backups

The platform can back up its own database nightly (Settings → Backups, "add the platform database").
Independently of that, the host runs a nightly `pg_dump` of its own: the
`xlaunch-db-backup.timer` systemd timer calls `/usr/local/sbin/xlaunch-db-backup.sh`, which dumps
the `xlaunch-db` container into `/data/xlaunch/backups/db` and snapshots the environment file into
`/data/xlaunch/backups/env`, keeping both for 14 days. A backup that only exists on the machine it
protects is not a backup: copy it off the host (object storage, another machine) on the same
schedule, and rehearse a restore. The operator's own accounts, sessions and API tokens are
deliberately excluded from those dumps.

## Mail

Sign-up, invitations, password resets and alerts go out by mail. The host must be able to reach a
mail relay. **DigitalOcean blocks outbound SMTP by default**; OVH and most bare-metal providers do
not. Until mail works, a new customer is held at "verify your email"; the operator can mark an
account verified from the console. Do not open sign-up to the public without working mail.

## Sign-up limits

Sign-up allows 3 attempts per 10 minutes per address and 3 per email per hour, and each failed
attempt counts. The password rule in production is at least 8 characters with upper and lower
case, a number and a symbol, and not a password known from a breach. A person who fails the rule
a few times is locked out for 10 minutes with `429 Too Many Requests`. The locks live in Redis
(`registration:ip:*`, `registration:email-identity:*`) and can be cleared by the operator.

## The API and proxies

The application trusts every proxy (`TrustProxies::$proxies = '*'`), so the address it sees is
whatever `X-Forwarded-For` carries. Two consequences:

- The per-team API allowed-address list is **not** a security control on a public instance,
  because a caller can set that header. Before customers rely on it, pin the trusted proxy to the
  instance's own proxy address in `app/Http/Middleware/TrustProxies.php`.
- On a single-operator instance, keep the API off the internet entirely: `deploy/api-guard.yaml`
  makes the proxy refuse `/api` to everyone but the loopback, and operators reach the API through
  an SSH tunnel to the platform's published port. Do not install that file on a selling-mode
  instance whose customers use the API.

## Tax

Automatic tax at checkout is off by default. Turn it on (`STRIPE_AUTOMATIC_TAX=true`) only after
the Stripe account's tax settings, including a head-office address, are complete; otherwise Stripe
refuses to open a checkout and every customer sees "Unable to confirm checkout".

## Upgrades

Releases are built through GitHub Actions (`xlaunch-release.yml`, dispatched by hand from `main` against a validated draft tag `vX.Y.Z`) and pushed to `ghcr.io` / `docker.io` (`northlatch/xlaunch`).

To deploy to Northlatch's live **`slvdev` (`100.80.196.5`)** host:

1. **Automated workflow (`.github/workflows/deploy-slvdev.yml`):** Dispatch with `version` (and optional `image_tag`). Requires `TS_OAUTH_CLIENT_ID`, `TS_OAUTH_SECRET`, and `SLVDEV_SSH_PRIVATE_KEY` on the `production` environment; pulls the release image into `slvdev`'s `localhost:5000` registry and runs `deploy/deploy-slvdev.sh --deploy`.
2. **Direct operator Tailscale CLI (`deploy/deploy-slvdev.sh`):**
   - `./deploy/deploy-slvdev.sh --check` inspects `slvdev` over Tailscale (`100.80.196.5`), verifies `localhost:5000`, prints active panel/DB state, and checks `gridframes.app/login`.
   - `./deploy/deploy-slvdev.sh --deploy <version> [image-tag]` runs `~/gridframes-server/release-deploy.sh` (updating `LATEST_IMAGE`, `XLAUNCH_VERSION`, and forcing recreate of `xlaunch`), runs `php artisan migrate --force`, and checks `https://gridframes.app/login`.
3. **Darwin/OrbStack Postgres invariant:** Do **not** flip retired OVH `10.28.242.*` VM or `localhost` `servers` rows in `xlaunch-db` to `is_reachable = true`; Coolify's host cron probes expect Linux `/proc` and `/data/xlaunch` paths. Manage hosted apps cleanly via compose + `localhost:5000` + `applications` tag sync.

*(The historical OVH workflow `.github/workflows/deploy-ovh.yml.retired` using `OVH_SSH_PRIVATE_KEY` was retired on 2026-11-25.)*

## Roadmap, as it stands

Things the product does not do yet, in the order they are planned:

1. **Provisioning machines.** Today a team connects servers it already has, within its tier's
   allowance. The next piece creates a machine for the team on the operator's infrastructure and
   attaches it, so "new machine" is one click. Scoped in Northlatch's GridFrames Machines
   proposal: Incus VMs on the operator's host, "GridFrames machine" as a server source, plan
   pools with billed overage, an SSH gateway and per-machine HTTPS, metering and lifecycle.
2. **An agent as the operator's front door.** The customer tells an agent what to run; the agent
   provisions, deploys and opens a shell through the platform's API. The API already exists; the
   agent surface is the work.
3. **Off-host backups.** The nightly dumps above still live on the host; object storage and a
   rehearsed restore are the missing half.
3. **A financial ledger in the platform.** Today Stripe is the book of record and the platform
   stores entitlement only (paid or not, which tier). A per-team ledger, invoice history and an
   operator revenue view are planned; until then, accounting lives in the Stripe dashboard.
4. **Payment providers as adapters.** Stripe is the only provider this release implements.
