# mikrotik-local-repo in Docker

An all-in-one container: lighttpd (device endpoints + web admin panel),
PHP-FPM, bash synchronization scripts, syslog-to-stdout, and a synchronization
loop instead of cron. The code lives in the image; all state lives in the
`/data` volume.

```
docker/
├── Dockerfile
├── compose.yaml
├── .env.example
├── README.md               ← this file
├── bin/entrypoint.sh       config generation, seeds, symlinks, startup
├── bin/sync-loop.sh        periodic sync_mikrotik_repo.sh
├── bin/mt-auth-backend.sh  lighttpd auth backend selector: htpasswd / LDAP
└── conf/
    ├── lighttpd-mirror.conf  vhost: NEWEST*/force_update/warmup/admin/protection
    ├── php-fpm-container.conf
    └── supervisord.conf.in
```

## Quick start

The `docker/` directory goes into the root of the cloned repository (the
repository itself is the build context):

```
git clone https://github.com/rajven/mikrotik-local-repo.git
cd mikrotik-local-repo/docker
cp .env.example .env                      # fill in WARMUP_TOKEN, ADMIN_*
docker compose up -d --build
docker compose logs -f                    # the first sync starts after ~90 s
```

Smoke test:

```
curl -i http://localhost/routeros/NEWEST7.stable      # X-Cache: MISS → HIT
curl "http://localhost/routeros/force_update.php?new_version=7.24.5&serial=TEST&model=RB5009"
# admin panel: http://localhost/mt-proxy/  (admin / ADMIN_PASSWORD)
```

Then point the devices at the mirror host as before — with static DNS records
`download.mikrotik.com` / `upgrade.mikrotik.com` → this host's IP (for the
"devices and host on the same LAN behind NAT" scenario, compose.yaml has a
commented-out `network_mode: "host"`).

## What lives where (host bind directory → `/data`)

The directory is set in `.env` (or directly in `compose.yaml`) via
`MIRROR_DATA_DIR` and is mounted into the container as `/data`:

```yaml
# compose.yaml (fragment)
    volumes:
      - ${MIRROR_DATA_DIR:-./data}:/data
# or hard-code it:      - /srv/mikrotik-mirror:/data
```

A relative path (`./data`) is resolved against the directory containing the
compose file, i.e. `mikrotik-local-repo/docker/data`; for production an
absolute one is better — `MIRROR_DATA_DIR=/srv/mikrotik-mirror`.

| Path in the container | (= `<MIRROR_DATA_DIR>/…`) | Contents |
|---|---|---|
| `/data/routeros` | `routeros/` | the mirror itself, `*.version.cache`, winbox, `.rsc` scripts (with `SITE_URL` substituted) and an `.md5` for each of them (rebuilt on every start) |
| `/data/state` | `state/` | `mt_proxy.db` (+WAL) — the entire policy and inventory |
| `/data/config` | `config/` | `config.sh`, `mt_proxy_config.php`, `fullchain.pem`, `.htpasswd` |

Permissions: the entrypoint creates the directories as root and hands them to
`www-data` (uid **33**); on the host the owner will show as `33:33` — that is
normal, not "broken". Before moving to another host:
`chown -R 33:33 <directory>`.

**A backup = a copy of the directory.** Stop the container, copy it out, put
it on the new host, change `MIRROR_DATA_DIR`, start:

```
docker compose stop
cp -a /srv/mikrotik-mirror /backup/mikrotik-mirror.$(date +%F)   # or rsync -a
```

For a live DB backup without stopping the volume:
`sqlite3 <directory>/state/mt_proxy.db ".backup /backup/mt_proxy.$(date +%F).db"`;
the rest (the mirror) is just files.

To switch back to a named volume: in `compose.yaml` comment out the bind line
and uncomment `- mirror-data:/data` (the `volumes:` block is already at the
bottom).

## Configuration: env vs files precedence

- `SITE_URL` — the mirror address **for devices** (their static DNS points to
  it). On every start, in the `.rsc` copies in the mirror:
  `http(s)://SERVER_NAME` → **the whole `SITE_URL` including its scheme**
  (i.e. a device always goes exactly where it is configured, even in the
  https-variant `install_updater.rsc`), a bare `SERVER_NAME` → host[:port],
  and `SERVER_IP` in `dns.rsc` → IPv4 (fallback: IPv6) from name resolution
  (failure is only a warning, the placeholder stays; the image has no `ping`,
  `getent` is used instead). The container's internal cache warm-up always
  targets itself: `http://localhost`.
- On the **first** start the entrypoint generates `/data/config/config.sh`
  and `mt_proxy_config.php` from `WARMUP_TOKEN` and rewrites `TARGET_DIR` to
  `/data/routeros`. From then on the env is ignored — edit the files in the
  volume (they are the project's regular files, with all the
  version/architecture arrays).
- To apply a new env to an existing volume:
  `docker compose exec mirror rm /data/config/config.sh` followed by
  `docker compose up -d` (or edit the file manually).
- Admin panel password: the login is `ADMIN_USER` (default `admin`), the
  password is `ADMIN_PASSWORD`; both are applied once, when `.htpasswd` is
  created. Without `ADMIN_PASSWORD` a random one is generated and printed to
  the container log. Alternative: a ready htpasswd hash in
  `ADMIN_PASSWORD_HASH` (e.g. the output of `openssl passwd -apr1 '...'`).
  To change it: delete `/data/config/.htpasswd` and restart. Instead of the
  file, the backend can be an LDAP directory — see the next section.

## LDAP authentication for the admin panel (optional)

The basic mode is Basic Auth against the `/data/config/.htpasswd` file. If
the network has a directory (Active Directory, OpenLDAP, FreeIPA), the admin
panel can be switched to it with environment variables — no config edits or
image rebuild needed, everything is enabled in `.env`:

```
MT_LDAP_AUTH=1
MT_LDAP_URL=ldaps://dc01.corp.example.com:636
MT_LDAP_BASE_DN=DC=corp,DC=example,DC=com
MT_LDAP_BIND_DN=CN=svc-mikrotik,OU=service-accounts,DC=corp,DC=example,DC=com
MT_LDAP_BIND_PASSWORD=svc-account-password
MT_LDAP_FILTER=(&(sAMAccountName=?)(memberOf=CN=mikrotik-admins,OU=groups,DC=corp,DC=example,DC=com))
```

How it works: the image's lighttpd carries `mod_authn_ldap` (the
`lighttpd-modules-ldap` package), and the config takes the auth backend and
the `auth.require` rules from the `bin/mt-auth-backend.sh` script via
`include_shell`. With `MT_LDAP_AUTH=1` the script prints an LDAP block
(`auth.backend = "ldap"`, hostname/base-dn/bind-dn/bind-pw/filter) and a
conditional `$HTTP["url"]` block with `auth.require` — `valid-user` or
`group=…` rules (see "Group restriction" below); with 0 — the same htpasswd
as before with the same `valid-user`. Configuration errors (missing
`MT_LDAP_URL`/`MT_LDAP_BASE_DN`, a scheme that is not `ldap(s)://`, a
password without bind-dn, a filter without `?`, non-printable characters in
values, an empty DN in `REQUIRE_GROUP`) make `lighttpd -tt` fail at container
start with an explicit message — the container never starts silently with a
broken config.

Variable semantics:

| Variable | Meaning | Default |
|---|---|---|
| `MT_LDAP_AUTH` | `1` — LDAP backend, `0`/unset — htpasswd | `0` |
| `MT_LDAP_URL` | `ldap://host:389` or `ldaps://host:636` | — (required for LDAP) |
| `MT_LDAP_BASE_DN` | user search base | — (required for LDAP) |
| `MT_LDAP_BIND_DN` | DN of the service account used for searching; empty — anonymous bind | empty |
| `MT_LDAP_BIND_PASSWORD` | service account password (only with `BIND_DN`) | empty |
| `MT_LDAP_FILTER` | search filter, `?` = login (lighttpd escapes LDAP special characters); AD: `(&(sAMAccountName=?)(memberOf=CN=…))`, OpenLDAP: `(uid=?)` | `(uid=?)` |
| `MT_LDAP_STARTTLS` | `1` — sets `auth.backend.ldap.starttls = "enable"` for `ldap://` | `0` |
| `MT_LDAP_CA_CERT` | path to a CA certificate **inside the container** for self-signed ldaps/STARTTLS (mount the file, e.g. to `/data/config/ldap-ca.pem`); goes both into `auth.backend.ldap.ca-file` (lighttpd) and into `TLS_CACERT` in `/etc/ldap/ldap.conf` (libldap/php-ldap) | empty |
| `MT_LDAP_TLS_REQCERT` | verification of the directory's server certificate in `/etc/ldap/ldap.conf`: `never`/`allow`/`try`/`demand`/`hard`; `never` is the typical choice for a domain controller with a self-signed certificate | empty (libldap default is `demand`) |
| `MT_LDAP_REQUIRE_GROUP` | restrict the admin panel to group membership: a group DN, several separated by `\|` (`dn1\|dn2`); rendered as `require => "group=…"` and verified natively by mod_authn_ldap | empty (`valid-user`) |
| `MT_LDAP_GROUP_MEMBER` | membership attribute for group checks: `member` — compared against the user's DN (groupOfNames/groupOfUniqueNames), `memberUid` — against the login (posixGroup) | `member` |

### Group restriction

There are two mechanisms, and the choice depends on **where the directory
stores membership**:

1. **An attribute on the user entry** (AD `memberOf`, FreeIPA, OpenLDAP with
   the memberof overlay enabled) — then the group goes into the search
   filter:
   `MT_LDAP_FILTER=(&(sAMAccountName=?)(memberOf=CN=mikrotik-admins,OU=groups,DC=corp,DC=example,DC=com))`.
2. **An attribute on the group entry** (groupOfNames/groupOfUniqueNames with
   `member: <user DN>`, posixGroup with `memberUid: <login>`) — such a lookup
   **cannot** be expressed as a filter on the user; the native
   mod_authn_ldap check is used instead:
   `MT_LDAP_REQUIRE_GROUP=cn=core_admin,ou=Groups,dc=example,dc=org`.
   On the wire, lighttpd — after the user authenticates successfully —
   searches for `(member=<user DN>)` with the base exactly at the group DN
   (for `MT_LDAP_GROUP_MEMBER=memberUid` — `(memberUid=<login>)`); a search
   hit grants access. Several groups: `dn1|dn2` — a hit in any one is enough.

Before configuring anything you can probe your directory with ldapsearch as
the service account:

```sh
# what the user entry stores (is there memberOf/group?)
ldapsearch -x -H ldap://ldap.example.org:389 \
  -D 'cn=wiki,ou=SpecialUsers,dc=example,dc=org' -w 'password' \
  -b 'OU=Users,DC=example,DC=org' '(cn=roman)' dn memberOf group
# what the group entry stores (member or memberUid?)
ldapsearch -x -H ldap://ldap.example.org:389 \
  -D 'cn=wiki,ou=SpecialUsers,dc=example,dc=org' -w 'password' \
  -b 'cn=core_admin,ou=Groups,dc=example,dc=org' '(objectClass=*)' member memberUid
```

If the user has no such attribute but the group carries `member:` — that is
variant 2 (`MT_LDAP_REQUIRE_GROUP`); if the group carries `memberUid:` —
variant 2 with `MT_LDAP_GROUP_MEMBER=memberUid`; if the user has `memberOf:`
— variant 1 (the filter). One unchangeable behavior to be aware of: a
group non-member's attempt logs `password doesn't match` in lighttpd — the
same message as for a wrong password; telling them apart is easiest via the
directory's wire log.

### `/etc/ldap/ldap.conf` (libldap)

libldap's TLS behavior for the directory is governed by the system-wide
`/etc/ldap/ldap.conf`: mod_authn_ldap has no directive of its own for
`TLS_REQCERT`, and php-ldap reads the same file. The entrypoint manages it on
**every** start:

- `/data/config/ldap.conf` exists → it is installed as `/etc/ldap/ldap.conf`
  as is (full manual control: `TLS_REQCERT`, `TLS_CACERT`, `BASE`, `URI`, …;
  the file lives on the volume and survives restarts and image updates);
- otherwise it is generated from env: `MT_LDAP_TLS_REQCERT` → a
  `TLS_REQCERT` line, `MT_LDAP_CA_CERT` → a `TLS_CACERT` line (the rest is
  Debian's commented defaults). The file header reminds you how to take it
  over manually.

The typical scenario is a domain controller with a self-signed certificate
when you have nowhere to put your own CA:

```
MT_LDAP_TLS_REQCERT=never
```

Valid values: `never` (no verification), `allow` (verify, but continue on
error), `try`/`demand`/`hard` (verify; they differ in behavior when the
server certificate is absent). `never` disables MITM protection on the path
to the directory — the entrypoint prints a WARNING about it to the log; for
production, `MT_LDAP_CA_CERT` with your own CA plus the default verification
is preferred. An invalid `MT_LDAP_TLS_REQCERT` value stops the container
start with an explicit error.

Switching the backend takes effect on a container restart:
`docker compose up -d` after editing `.env`. The service account password is
passed via env (like `ADMIN_PASSWORD`) and is never printed to the log; the
`.htpasswd` file keeps being created even with LDAP enabled and remains a
working fallback if you remove the variables. lighttpd rejects an empty bind
password outright (`allow-empty-pw = "disable"`); group membership via a
`memberOf` filter is the standard way to grant access to a specific group
only; the search runs under the service account, not under the user's login.
An unreachable directory provides neither an auth bypass nor a web server
crash: lighttpd closes the request (fail-closed; the log shows
`ldap_sasl_bind_s(): Can't contact LDAP server`). `php-ldap` is installed in
the image for the future (in case the panel code ever needs LDAP auth too);
for now lighttpd handles LDAP itself.

Checking against a live directory: open `/mt-proxy/` and log in with a
domain account from the group; at container start the log will show the line
`Admin UI auth backend: LDAP (...)`. If the directory is unreachable,
lighttpd returns 401 for Basic Auth (fail-closed) and the log shows an ldap
error; check that `MT_LDAP_URL` is reachable from the container and the CA
certificate. On TLS handshake errors (a self-signed DC certificate) the log
shows `TLS: certificate verify failed` — either set `MT_LDAP_CA_CERT`, or,
if the CA is unavailable, `MT_LDAP_TLS_REQCERT=never`.

## Differences from / additions to the bare-metal setup

- **Two build-time patches** (see `Dockerfile`): the SQLite path from env
  (`MT_PROXY_DB_PATH`) and the `WARMUP_URL="${SITE_URL}/..."` line →
  `WARMUP_URL="http://localhost/..."`, i.e. a self-call instead of
  `SITE_URL` (that address is for devices; a reverse proxy may sit on top of
  it). The warm-up call itself already passes wget `-O /dev/null`: without
  it wget saved an HTML report into a `ros-warmup.php?token=...` file inside
  the mirror. Everything else is the repository code as is.
- **The device `.rsc` scripts are prepared at container start**:
  `SITE_URL`/`SERVER_IP` substitution (see "Configuration") and an `.md5`
  next to **every** `.rsc` in the mirror (`BackupAndUpdate.md5` is verified
  by the updater on devices, the rest just come along).
- cron is replaced by a loop with the `SYNC_INTERVAL_HOURS` interval
  (3 hours by default, the first run after `SYNC_START_DELAY` seconds).
- Script logs (`logger`) are relayed to the container's stdout
  (`busybox syslogd -O /dev/stdout`), PHP goes to stderr/stdout as well.
  lighttpd's own logs (errorlog and accesslog) go through the same syslog
  (`server.errorlog-use-syslog` / `accesslog.use-syslog`), so in
  `docker logs` they carry the syslog prefix `<29>Nov 19 … lighttpd[…]: …`.
  This is deliberate: lighttpd opens its log files AFTER dropping privileges
  to `www-data`, and re-opening `/dev/stderr` (the file supervisord holds)
  without permissions used to knock the server into a restart loop
  (`opening errorlog '/dev/stderr' failed: Permission denied`). The
  `/dev/log` socket is opened once and survives the privilege drop;
  `/healthz` accesses are still not written to the accesslog.
- supervisord itself stays root (`user = root` in `[supervisord]` — lighttpd
  binds :80 and drops privileges itself; that is the intended mode, not an
  oversight), and its XML-RPC socket (`supervisorctl`) is protected by a
  login/password pair that the entrypoint generates randomly at every start
  and writes into the rendered `/etc/supervisor/supervisord.conf` — the
  secret is not baked into the image; `supervisorctl status/restart …`
  works unchanged, since it reads the same file.
- Synchronization is guarded by a shared lock (`SYNC_LOCK_FILE`):
  overlapping runs of cron, the container loop and a manual
  `download_ros.sh` do not fight over markers and unpacking. A second run
  while the first is in progress exits with the message
  `Another synchronisation is already running`.
- There is a single web server (lighttpd+FPM); the FPM/mod_php
  auto-detection is not needed.

## Useful commands

```
# one-shot forced sync
docker compose exec -u www-data mirror /usr/local/bin/sync_mikrotik_repo.sh force
# fetch a specific old version
docker compose exec -u www-data mirror /usr/local/bin/download_ros.sh 6.49.17
# manual cache warm-up (from inside the container)
docker compose exec mirror sh -c '. /usr/local/bin/config.sh; wget -qO- "http://localhost/routeros/ros-warmup.php?token=${WARMUP_TOKEN}"'
# state
docker compose exec mirror sh -c 'supervisorctl -s unix:///run/supervisor.sock status || true'
# container health (HEALTHCHECK from the Dockerfile — GET /healthz)
docker compose ps        # STATUS: healthy
```

## Limitations of the containerized version

- **Volume permissions**: the entrypoint hands `/data/*` to `www-data` only
  for the top-level directories (a recursive chown of tens of gigabytes at
  startup is evil). When restoring from a backup on a bind mount after a
  move: `docker compose exec mirror chown -R www-data:www-data /data`.
- **Special characters**: `WARMUP_TOKEN` ends up in a `sed` substitution
  during config generation, so the entrypoint validates it at start:
  letters, digits, `_`, `-` are allowed — anything else stops the container
  with an explicit error (fail-closed). The placeholders from `.env.example`
  (`change-me-to-a-random-secret`, `CHANGE_ME`) pass the check but produce a
  WARNING — substitute your own random token (`pwgen 20 1`).
- **No TLS**: devices talk over HTTP (and `mode=http` on ROS 7) — same as
  the base README scenario. HTTPS is a separate layer (a reverse proxy, or
  `certbot` in the container later).
- Ports: only 80 is exposed; the admin panel and the device endpoints are
  not split across vhosts — the protection is the same as in the README
  (Basic Auth + UA gate + token).
- Image update: `docker compose up -d --build` after a `git pull`; the
  configs in the volume stay yours. If the repository changed the `.rsc`
  scripts, they will overwrite the copies in the mirror (`install -C`), the
  host substitution and all md5 files are rebuilt.
- **A `SITE_URL` change takes effect on restart**: the `.rsc` files in the
  image carry placeholders, so every start re-installs the copies into the
  mirror (`install -C`) and substitutes the current `SITE_URL`; the md5
  files are rebuilt automatically. A `docker compose up -d` after editing
  `.env` is enough. The flip side: **manual edits to `/data/routeros/*.rsc`
  do not survive** — customize the scripts in the repository / image source
  instead. `dns.rsc`: `SERVER_IP` is substituted only if `SITE_URL` resolves
  to an address (a hostname does not work in MikroTik static DNS entries,
  it must be an IP).
- For very large fleets: `pm.max_children`, buffers — tune on site; the
  project itself is deliberately single-machine.
