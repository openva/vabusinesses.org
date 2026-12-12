# Virginia Businesses

Website for Virginia State Corporation Commission data.

[![CI](https://github.com/openva/vabusinesses.org/actions/workflows/ci.yml/badge.svg)](https://github.com/openva/vabusinesses.org/actions/workflows/ci.yml)
[![Quality Gate Status](https://sonarcloud.io/api/project_badges/measure?project=openva_vabusinesses.org&metric=alert_status)](https://sonarcloud.io/summary/new_code?id=openva_vabusinesses.org)
[![Dependency Vulnerability Analysis](https://app.snyk.io/test/github/openva/vabusinesses.org/badge.svg?targetFile=package.json)](https://app.snyk.io/test/github/openva/vabusinesses.org?targetFile=package.json)

## Contents

- [Running locally](#running-locally)
- [Running tests](#running-tests)
- [Architecture](#architecture)
- [Updating the data](#updating-the-data)
- [Deployment](#deployment)
  - [Repository secrets](#repository-secrets)
  - [Server configuration](#server-configuration) — environment variables
  - [Maps](#maps)
- [Dependencies](#dependencies)

## Running locally

```sh
./docker-run.sh     # start; serves http://localhost:5001/
./docker-stop.sh    # stop
```

`docker-run.sh` builds the image, installs Composer dependencies inside the
container, and checks that the site answers with a `200` before reporting
success.

To use a different port, set `WEB_PORT`:

```sh
WEB_PORT=5002 ./docker-run.sh
```

Port 5000 is deliberately avoided: macOS runs AirPlay Receiver there, which
intercepts requests and answers `403 Forbidden` before they ever reach Apache.
(It can also be turned off in System Settings › General › AirDrop & Handoff.)

## Running tests

```sh
./run-tests.sh                        # from outside the container
TEST_SOURCE_DATA=1 ./run-tests.sh     # also test the SCC download and rebuild
```

End-to-end and functional tests live in `deploy/tests/`. Inside the container
they can be run directly with `deploy/tests/run-all.sh`, which runs the shell
tests and then PHPUnit.

The source-data tests download the full SCC dataset and rebuild the database,
which takes several minutes and depends on the SCC being reachable. They are
therefore skipped unless `TEST_SOURCE_DATA=1` is set, or there is no database to
test against.

## Architecture

Every page fetches its data from this site's own public API over HTTP, rather
than querying the database directly. That is on purpose: the website is a
consumer of the same API third parties use, so a regression in the API breaks the
website too, and gets noticed straight away. It should stay that way.

Because the server makes those requests to itself, it has to be able to reach
itself. The request is addressed to this site *by name* — the server hosts
several sites, and Apache needs the hostname to route to the right virtual host;
requesting the server's IP address lands on whichever vhost is the default — but
the connection is pinned to `127.0.0.1` with `CURLOPT_RESOLVE`, so it never
leaves the machine.

That hostname is checked against `$known_hosts` in `includes/header.php`. Add any
alias the site is served under; the first entry is the canonical one. The check
matters: `SERVER_NAME` reflects the client's `Host` header unless Apache sets
`UseCanonicalName On`, so an unvalidated value there would let a request carrying
`Host: 169.254.169.254` redirect the server's own API calls to an address of the
client's choosing.

Set `VABUSINESSES_API_URL` (for example `http://127.0.0.1:8080`) to bypass all of
that and name the API's address explicitly.

Business records live in six SQLite tables — `corp`, `llc`, `lp`, `gp`, `bt` and
`psa` — listed in `Business::ENTITY_TABLES`. Entity IDs do not collide between
them, so a lookup by ID tries each in turn rather than inferring the table from
the ID's first character.

## Updating the data

`scripts/update.sh` downloads the SCC bulk data, cleans it, and rebuilds
`data/vabusinesses.sqlite`. It runs weekly from `deploy/crontab`.

The SCC gates bulk downloads behind a cookie-consent interstitial: requesting the
file directly returns a `302` to `/Cookie/CookieConsent` rather than the ZIP. The
updater first POSTs to `/Cookie/StoreCookieConsent` — with an empty body, or the
server answers `411 Length Required` — to obtain a `cookiesAccepted` cookie, then
downloads using it.

The archive no longer ships `Tables.csv`, which `load-data.sql` imports for the
code-to-description lookups, so it is regenerated from the checked-in
`includes/tables.json`.

### Locality files

Each update also writes `data/localities/<slug>.csv`, one file per county,
independent city and incorporated town (`albemarle-county.csv`,
`charlottesville-city.csv`, `scottsville-town.csv`), plus an `index.json`
describing them. `/data/` lists them. They are built by
`scripts/build-locality-files.php`, which runs after the map rebuild. If it
fails, the run still succeeds and last week's files stay up.

Businesses are placed by their geocoded coordinates, tested against
`boundaries.geojson`, never by the `City` field: a "Charlottesville" address is
as often in Albemarle County as in the city. A town is part of its county, so a
business in Scottsville appears in both files. An address that hasn't been
geocoded appears in no locality file.

`boundaries.geojson` holds full-resolution Census TIGER boundaries (simplified
to within one metre). Both this and the map's per-locality counts use it, through
`includes/class.Boundaries.php`, so the two always agree. That class respects
holes in boundaries, which matters in Virginia: Albemarle County is a ring around
Charlottesville, and 16 other localities have holes. `municipalities.geojson`, by
contrast, is a generalised file used only to draw the map in the browser. To regenerate the boundaries after a TIGER release,
download and unzip the national county file and Virginia's place file, then run:

```sh
php scripts/build-boundaries.php tl_2025_us_county.shp tl_2025_51_place.shp
```

### Quirks of the SCC data

The shape of the data has changed since this site was first written:

- **Entity IDs gained a character.** `F000032` is now `F0000325`. Both widths are
  accepted, so existing links keep working.
- **IDs are validated structurally** — one letter or digit, then six or seven
  digits — rather than against a list of known prefixes. The SCC has added
  prefixes over time (`J` and `K` with general partnerships, `B` and `C` with
  business trusts), and an allowlist silently 404s each new type.
- **Every field arrives padded** with a leading tab and trailing spaces, which
  `scripts/trim-csv.php` strips. That trimming is CSV-aware; a plain
  `sed 's/ *, */,/g'` would rewrite the comma inside `"AMERICAN BRANDS, INC."`.
- **`Status` and `IndustryCode` now hold descriptions** (`INACTIVE`,
  `0 - General`) rather than the numeric codes the lookup tables expand, so a
  value with no lookup match is shown as-is.
- **There is a new `StatusReason` column.**
- **Registered agent localities are FIPS codes.** `RA-Loc` holds Virginia county
  and city FIPS codes, but the SCC's own lookup table (`TableID` 05) stops at
  code 901 and covers only a seventh of the codes in the data. The rest are
  resolved from `includes/localities.json`, generated from the Census TIGER file
  in `municipalities.geojson` by `scripts/build-localities.php`. Between the two,
  88% of records resolve to a name; the remainder are an SCC-internal 970-999
  block for unincorporated communities, and are omitted rather than shown as a
  bare number.
- **Three entity types postdate this site**: general partnerships (`GP.csv`,
  ~7,500 entities), business trusts (`BT.csv`, ~1,900) and public service
  authorities (`PSA.csv`, ~130). They share `LP.csv`'s schema and are loaded
  alongside the original three. They are treated as optional: if the SCC stops
  shipping one, the run says so and carries on rather than failing.

## Deployment

`.github/workflows/ci.yml` builds the site, runs the tests, and deploys `master`
to S3 and CodeDeploy.

Code quality is analysed by SonarCloud's Automatic Analysis, which runs
server-side against the repository rather than from CI. There is no scan step in
the workflow: SonarCloud refuses to accept both, failing the CI scan with *"You
are running CI analysis while Automatic Analysis is enabled."* See the note at
the top of `sonar-project.properties` for what that costs and how to switch back.

### Repository secrets

Set these under Settings → Secrets and variables → Actions:

| Secret | Used for |
| --- | --- |
| `AWS_ACCESS_KEY_ID` | S3 upload and CodeDeploy |
| `AWS_SECRET_ACCESS_KEY` | S3 upload and CodeDeploy |
| `MAPBOX_TOKEN` | Map tiles (see [Maps](#maps) -- public by design) |

The AWS credentials are not written into the deployment bundle. The Mapbox token
is, because the browser needs it; it is a public token, not a secret.

### Server configuration

The website and the updater read their configuration from two different places,
and it is worth being clear about which is which.

**The website** reads environment variables that Apache passes to PHP. Setting a
variable in a shell, or in `/etc/vabusinesses.env`, does *not* reach it: PHP
under Apache sees only what Apache puts in its environment, and `php.ini` cannot
set one under mod_php. `SetEnv` is the mechanism.

These live in **`.htaccess`**, at the top, so that they sit in the repository
next to the code that reads them rather than in a vhost nobody remembers to
look at:

```apache
SetEnv STATIC_API_URL https://data.vabusinesses.org
```

A vhost can still override any of them, which is how one server can differ from
the checked-in default. All are optional; the site works without any.

| Variable | Effect if unset |
| --- | --- |
| `STATIC_API_URL` | Business records are fetched from this site's own `/api/` rather than from the static JSON in S3. See [Maps](#maps). |
| `MAPBOX_TOKEN` | Falls back to the token committed in `includes/header.php`. Set this only to override it, for example in development. |
| `MAPBOX_STYLE` | `mapbox/streets-v12`. |
| `VABUSINESSES_API_URL` | The site works out how to reach its own API; see [Architecture](#architecture). Set it when that fails. |

**The updater** is a shell script run from cron, so it reads a shell file rather
than Apache's environment. It posts to Slack when an update fails, taking the
webhook from `/etc/vabusinesses.env`, which lives on the server and is
deliberately not part of the deployed code:

```sh
sudo tee /etc/vabusinesses.env > /dev/null <<'ENV'
SLACK_WEBHOOK_URL="https://hooks.slack.com/services/..."
ENV
sudo chmod 600 /etc/vabusinesses.env
```

Set `VABUSINESSES_ENV` to read it from somewhere else. If the file is missing the
update still runs, and says so instead of notifying.

### Maps

Business pages show a locator map when the address has been geocoded. Tiles come
from Mapbox.

The access token is injected at build time from the `MAPBOX_TOKEN` repository
secret: `scripts/build-mapbox-config.php` writes it into `includes/mapbox.php`,
which is gitignored and travels in the deployment bundle. Set `MAPBOX_STYLE` as a
repository *variable* to override the default style.

**The token is not, and cannot be, hidden from visitors.** A Mapbox `pk.` token
is sent by the browser when it fetches tiles, so it appears in the page source
and in the network tab no matter where it is stored -- Mapbox designs public
tokens to be exposed this way. Build-time injection keeps it out of git and out
of server configuration, which is worth doing; it is not a secret in the browser.
Restrict it by URL in the Mapbox dashboard and scope it to `styles:tiles`. The
build refuses an `sk.` token outright.

**Maps will not render locally** unless the URL restriction allows it: Mapbox
rejects tile requests whose `Referer` is not on the allowlist, so a site served
from `http://localhost:5001/` gets a 403 and a blank map. Either add
`http://localhost:5001/*` to the token's allowed URLs, or set `MAPBOX_TOKEN` in
the environment to an unrestricted development token -- the environment takes
precedence over the committed value:

```sh
docker exec -e MAPBOX_TOKEN=pk.your_dev_token vabusinesses ...
```

Leaflet is vendored at build time by `npm run build` into `vendor-assets/`, not
loaded from a CDN, and is only requested on pages that actually have a map. The
Content-Security-Policy in `.htaccess` allows `api.mapbox.com` for tiles;
everything else stays same-origin.

#### The static API

Business records shown in map popups are fetched from a tree of JSON files in
S3, one per entity, rather than from this site's API. A single popup can make 25
requests, so serving those from object storage is the difference between 25
database queries and none.

Set `STATIC_API_URL` to its base (see [Server configuration](#server-configuration));
without it, the map falls back to `/api/`. The files are laid out by the first
four characters of the entity ID:

    https://data.vabusinesses.org/entity/0000/00000828.json

That requires three things of the bucket, none of which this repository controls:
the objects must be publicly readable, `data.vabusinesses.org` must resolve to
it, and CORS must allow `https://vabusinesses.org` as an origin. The tree is
built by [crump](https://github.com/openva/crump), not here.

Note that the static files use lowercase field names (`name`, `city`) while this
site's own API uses the SCC's capitalisation (`Name`, `City`). The map accepts
either.

Coordinates come from `data/addresses.db`, a geocode cache built by the
[crump](https://github.com/openva/crump) project. It is keyed by an MD5 of a
normalised address, and `Geocode::hash()` reproduces that recipe exactly -- it is
a compatibility contract, and changing it makes every lookup miss silently.

That file is not in the deployment bundle. `deploy/postdeploy.sh` fetches it from
`s3://data.vabusinesses.org/addresses.db` with `aws s3 sync`, so the ~100 MB
transfers only when the object is newer or a different size than the local copy.
The EC2 instance role therefore needs `s3:GetObject` on that object and
`s3:ListBucket` on the bucket. A failure is not fatal: an existing copy is kept,
and without any copy the pages simply render without maps.

## Dependencies

Composer runs inside the container, against the same PHP the site runs on, and
`./docker-run.sh` fails if it does not succeed.

Smarty, AltoRouter and PHPUnit are held at the oldest releases that support PHP 8
— Smarty 4 rather than 5, to avoid its template changes, since the site uses a
single template and only `assign()` and `display()`.

Note that `vendor/` is gitignored, so a fresh clone has none: run
`./docker-run.sh`, which installs dependencies as part of standing the site up.

