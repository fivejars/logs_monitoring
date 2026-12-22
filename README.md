# Logs monitoring

Provides endpoints that indicate about errors in the log files, about cron that
stopped running and about Drush that stopped working from the CLI.

Requires Drupal 10.3 or newer and PHP 8.1 or newer. The Drush heartbeat
additionally needs Drush 12.5 or newer, which is what discovers commands from
`src/Drush/Commands`.

## Configuration
In the form /admin/config/development/logs-monitoring-settings, reachable from
the *Settings* tab of /admin/reports/monitoring, should be set:
1) paths to logs
2) a count of rows in the end where a search will be performed
3) a list of the words that indicate errors
4) a max age per log, in seconds
5) the cron max age, in seconds
6) the Drush heartbeat max age, in seconds.

All three checks also appear on /admin/reports/status, so the same state is
visible to anyone already looking at the status report.

> **After running database updates, export configuration.** The update hooks
> create the `rest.resource.logs_monitoring_cron` and
> `rest.resource.logs_monitoring_drush` config entities and grant the matching
> role permissions. On a site that keeps configuration in version control, the
> next `drush config:import` deletes anything not present in the sync directory
> — which silently removes the endpoints and leaves your monitor alerting with
> no visible cause. Run `drush config:export` and commit the two
> `rest.resource.*` files together with `user.role.anonymous` and
> `user.role.authenticated`.

### The overview page

/admin/reports/monitoring shows the live result of all three checks in one
table - exactly what an uptime monitor polling the endpoints would see at that
moment, including the per-log breakdown, any failing Ultimate Cron jobs, and the
CLI diagnostics from the last Drush heartbeat. It also lists each endpoint as an
absolute link, ready to paste into a monitor, and reports a route that has gone
missing rather than rendering a link that would 404.

A *Settings* tab leads to the settings form and back again, so the two are
reachable from each other even though they live under different roots.

Use it to answer "is the monitor right?" without waiting for a poll. If this page
and your alerts disagree, the monitor configuration is wrong rather than the
check.

It requires *administer site configuration*, the same permission as the settings
form - so by default only user 1 and roles flagged as administrator can reach it,
and nothing is granted to anonymous. The endpoints themselves stay open to
anonymous, because a monitor cannot authenticate.

The checks run in-process rather than over HTTP. A request to our own site would
have to guess a reachable base URL, would pass through whatever authentication
sits in front of the environment, and would appear in the very access logs this
module reads.

### Usage

Every endpoint lives under /admin/reports/monitoring/:

| Check | Path |
| --- | --- |
| Overview page | `/admin/reports/monitoring` |
| Logs | `/admin/reports/monitoring/logs` |
| Cron | `/admin/reports/monitoring/cron` |
| Drush | `/admin/reports/monitoring/drush` |

The logs endpoint used to be at `/admin/reports/logs-monitoring`. That path still
works and returns the identical response, because it is already configured in
uptime monitors and a monitoring URL that starts answering 404 is the one kind of
breakage nobody notices — it looks like healthy silence. Only the new paths are
guaranteed going forward, so move your monitors when convenient.

#### Logs
The module provide REST endpoint /admin/reports/monitoring/logs where a list
of logs with their statuses will be provided. It can be used by Uptimerobot to detect errors.
Returns HTTP status codes:
- 200 - every configured log is healthy
- 503 - at least one log is unhealthy

A log is unhealthy when any of these is true:

| `status` | Meaning |
| --- | --- |
| `NOK` | One of the configured error words was found. |
| `Not found.` | The configured path does not exist. |
| `Unreadable.` | The path exists but cannot be read — wrong owner, wrong mode. |
| `Stale.` | Nothing has been written for longer than the log's max age. |

The last three matter as much as the first. A rotated, renamed or
permission-denied log cannot be searched at all, and a log nobody is writing to
produces no error text to find — both would otherwise report healthy.

`Stale.` is the general form of the cron check below: give each log a max age and
the endpoint alerts when whatever writes to it stops. Every log has one — it
defaults to an hour if left empty.

For a log that is only written when something goes wrong, silence *is* the
healthy state, so a normal max age would report it stale forever. Give those a
deliberately long value such as `31536000` (a year) to take them out of the
staleness check while keeping the error-word search.

#### Cron
The REST endpoint /admin/reports/monitoring/cron reports how long ago cron last
completed. Point a second Uptimerobot monitor at it.
Returns HTTP status codes:
- 200 - cron completed within the configured max age
- 503 - cron has not completed within the configured max age, or never ran

Example response:

```json
{
  "check": "cron",
  "status": "ok",
  "last_run": 1753600000,
  "age_seconds": 312,
  "threshold": 3600
}
```

`status` is one of `ok`, `stale` or `never`. When it is `never` there is no
`system.cron_last` timestamp yet and `age_seconds` is `null`.

Core's `Cron::run()` calls `invokeCronHandlers()`, then `processQueues()`, and
only then `setCronLastTime()`, so a cron run that dies part way through — fatal
error, PHP timeout, OOM, killed worker — never advances the timestamp. The
endpoint therefore detects a cron that fails as well as one that was never
triggered.

**What it does not detect:** a queue worker that throws on every item. Core
catches `\Exception` in `Cron::processQueue()`, logs it and leaves the item
queued, so cron still reaches `setCronLastTime()` and this check still reports
`ok`. A broken third-party sync is exactly this shape. Cover it by pointing a
log config at the Drupal error log, where those exceptions are recorded.

##### With Ultimate Cron installed

A single timestamp is a poor signal on an Ultimate Cron site. Every job is
scheduled independently and per-job failures are caught by design so one bad job
cannot stop the others — which means a broken job leaves `system.cron_last`
looking perfectly healthy.

Enable the bundled **Logs monitoring: Ultimate Cron** submodule
(`logs_monitoring_ultimate_cron`) and this endpoint also inspects every enabled
job, reporting `degraded` with HTTP 503 when cron itself is firing but a job is
not:

| `reason` | What happened |
| --- | --- |
| `failed` | The job's last scheduled run logged an error or worse. |
| `unfinished` | The run started and never completed — fatal, OOM, killed worker. Jobs currently holding their lock are skipped, since a running job looks identical until it finishes. |
| `behind` | The job is more than *Cron max age* past its own next scheduled time. |

The response names the offending jobs, so the alert tells you where to look:

```json
{
  "check": "cron",
  "status": "degraded",
  "last_run": 1753600000,
  "age_seconds": 120,
  "threshold": 3600,
  "jobs_checked": true,
  "failing_jobs": [
    {
      "job": "node_cron",
      "title": "Node cron",
      "reason": "failed",
      "detail": "Uncaught TypeError in node_cron()..."
    }
  ]
}
```

Each job's own schedule decides whether it is late — Ultimate Cron computes that
via its scheduler plugin, so a weekly job is not judged against a 15-minute one.
*Cron max age* is reused as the grace period, because Ultimate Cron's own
catch-up tolerance defaults to 0 and a job counts as behind the instant its
scheduled time passes, before the launcher has reached it. Alerting on that would
flap on every poll.

Disabled jobs are ignored. Add job IDs to *Jobs to exclude* on the settings form
for jobs whose failures should not page anyone.

Requires Ultimate Cron `8.x-2.0-beta1` or newer, which is the release supporting
Drupal 10.1+ and 11. Nothing is added on sites without the submodule — the extra
keys simply do not appear in the response.

The integration is a submodule rather than a runtime check inside the main
module, so the Ultimate Cron dependency is declared rather than guessed at: the
code cannot be reached without it, and the main module contains no reference to
it at all. It plugs in through two hooks, documented in `logs_monitoring.api.php`
and usable by anything else that can tell a check is unhealthy:

| Hook | Purpose |
| --- | --- |
| `hook_logs_monitoring_problems($check)` | Report reasons a check is unhealthy beyond its own staleness. Any problem returned makes the endpoint answer 503 `degraded`. |
| `hook_logs_monitoring_response_alter(&$data, $check)` | Add detail to the response body, so the alert names what broke. |

#### Drush

The REST endpoint /admin/reports/monitoring/drush reports how long ago Drush
last completed a health check from the CLI. Point a third Uptimerobot monitor
at it.

Returns HTTP status codes:
- 200 - the heartbeat was recorded within the configured max age
- 503 - the heartbeat is older than the configured max age, or was never
  recorded

Example response:

```json
{
  "check": "drush",
  "status": "ok",
  "last_run": 1753600000,
  "age_seconds": 312,
  "threshold": 3600
}
```

`status` is one of `ok`, `stale` or `never`. When it is `never` no heartbeat has
been recorded yet and `age_seconds` is `null`. Users with the *administer site
configuration* permission also get a `meta` object holding the CLI PHP version
and SAPI, the Drush version, the hostname, the system user and how long the check
took - the values needed to work out why a heartbeat went stale. It is withheld
from everyone else so an anonymous uptime monitor is not handed the host's
internals.

##### How it works

A web request cannot test Drush. Shelling out from the web server would run
under the wrong PHP SAPI, the wrong user and the wrong environment, which is
exactly where CLI-only breakage hides. So the check is inverted: the CLI does
the work and the endpoint only reads the result.

`drush logs-monitoring:heartbeat`, scheduled in the system crontab, bootstraps
Drupal, runs a real database query, runs an entity query and only then records a
timestamp in Drupal State. The write is last on purpose - any failure above it
leaves the previous timestamp in place, the endpoint goes stale and your monitor
alerts. Nothing has to push a failure anywhere, which is what makes this a dead
man's switch rather than a report that can itself go missing.

Anything that stops scheduled Drush from completing is caught: a broken
`vendor/` directory, a CLI PHP upgrade that no longer matches the codebase, a
`settings.php` the cron user cannot read, database credentials that only work
over the web server's socket, a PHP memory limit that differs between SAPIs, or
a crontab entry that was removed during a deploy.

Note what that last one implies: a stale heartbeat means *scheduled Drush
execution* is broken, which is not the same claim as "the Drush binary is
broken". Whoever gets paged should check the crontab first. A dead crontab will
also make the cron endpoint go stale, so expect both monitors to fire together.

##### Setup

1. Verify the command runs at all:

   ```bash
   cd /var/www/example.com
   vendor/bin/drush logs-monitoring:heartbeat
   ```

   On a multisite, add `--uri=example.com`.

2. Schedule it as the user that owns the codebase - not root, or it will leave
   root-owned files in the Drupal file system and caches. For a single site the
   crontab line needs nothing but Drush:

   ```cron
   */15 * * * * flock -n /run/lock/lm-hb.lock timeout 120 /var/www/example.com/vendor/bin/drush logs-monitoring:heartbeat -q
   ```

   `flock` stops overlapping runs piling up and `timeout` stops a hung database
   wedging cron. For a multisite, or if you want one entry that loops over
   several sites, use the bundled wrapper instead - see below.

3. Set the *Drush heartbeat max age* on the settings form comfortably above the
   crontab interval, so one missed run does not raise an alert. With the
   15-minute schedule above, 3600 seconds tolerates three consecutive failures
   before alerting.

4. Add the Uptimerobot monitor for /admin/reports/monitoring/drush.

Until the first heartbeat is recorded the endpoint answers 503 `never`, and
/admin/reports/status says so - including a note when Drush 12.5 or newer is not
present in the codebase at all, which is the one case where the crontab entry
exits successfully while recording nothing.

##### The wrapper script

`scripts/drush-healthcheck.sh` adds a lock, a timeout, a loop over the sites of
a multisite, a `drush version` pre-flight that produces a readable error when
the binary itself is broken, and an optional outbound ping. It is optional; the
crontab line above covers a single site without it.

```bash
cp scripts/drush-healthcheck.conf.example /etc/drush-healthcheck.conf
$EDITOR /etc/drush-healthcheck.conf
```

`DRUPAL_ROOT`, `DRUSH_BIN` and `DRUSH_HC_SITES` are required. The script exits 2
without them rather than probing for a docroot: a wrong guess would report a
different site as healthy, which is worse than not running at all.

It needs bash. Starting it as `sh drush-healthcheck.sh` bypasses the shebang, so
it re-execs itself under bash rather than letting dash report `Bad substitution`
where a health verdict should be. Relative paths for `--root` and `--drush` are
fine — the binary is resolved against your current directory before the script
changes into the Drupal root.

```cron
*/15 * * * * /var/www/example.com/web/modules/contrib/logs_monitoring/scripts/drush-healthcheck.sh -q
```

`-q` keeps cron silent on success and still mails you the stderr of a failure.

Run `scripts/drush-healthcheck.sh --help` for all options. Exit codes: 0
healthy, 1 a check failed, 2 bad usage or configuration, 3 another instance is
running.

##### Optional: external dead man's switch

Setting `DRUSH_HC_PING_URL` makes the script curl a URL once every site has
passed, for use with Healthchecks.io, Cronitor or an Uptimerobot heartbeat
monitor. That takes Drupal out of the alert path entirely, so a broken web stack
cannot mask a Drush failure. It needs outbound network access from the server
and keeps the monitoring configuration outside the repository, so treat it as a
complement to the endpoint rather than a replacement.

On a multisite the URL must contain `{site}`, which is replaced with the site
URI. A single shared URL cannot say which site it is reporting on, so a healthy
site would keep the switch green while another one is dead; the script exits 2
rather than let that happen.

## Configuring Uptimerobot

Three monitors, one per endpoint. All three answer 200 when healthy and a
non-2xx when not, which is exactly what Uptimerobot's default HTTP monitor
alerts on — so there is nothing unusual to configure.

### 1. Create the monitors

For each of the three endpoints:

- **Monitor Type**: `HTTP(s)`
- **Friendly Name**: `example.com — cron` (and `— drush`, `— logs`)
- **URL**: the full endpoint URL, for example
  `https://example.com/admin/reports/monitoring/cron`
- **Monitoring Interval**: 5 minutes is fine. It must be shorter than the max
  ages you configured, or an outage can start and end between two polls.

| Monitor | URL |
| --- | --- |
| Logs | `https://example.com/admin/reports/monitoring/logs` |
| Cron | `https://example.com/admin/reports/monitoring/cron` |
| Drush | `https://example.com/admin/reports/monitoring/drush` |

If you already have a monitor on the old `/admin/reports/logs-monitoring`, it
keeps working — repoint it at the new path when convenient.

No `?_format=json` is needed. Each resource declares a single format, which makes
json the default for its route — a plain GET works. Appending it does no harm if
you prefer to be explicit.

### 2. Leave these settings alone

- **Keyword monitoring**: not needed, and do not use it. The status code is the
  signal; matching on body text would break the moment a status string changes.
- **Authentication**: none. The endpoints are granted to anonymous on install
  precisely so a monitor can reach them without credentials.
- **Alert When Down**: default. Any non-2xx counts, so 500, 503 and a 403 from a
  lost permission all page you.

### 3. Set the thresholds to match the interval

On /admin/config/development/logs-monitoring-settings, each max age should be
comfortably larger than how often the thing it watches is supposed to run — at
least three times the interval, so one missed run does not page anyone:

| Setting | Rule of thumb |
| --- | --- |
| Cron max age | ≥ 3× your cron interval |
| Drush heartbeat max age | ≥ 3× the crontab interval of the heartbeat |
| Per-log max age | ≥ 3× how often that log's writer runs, or a year for an error-only log |

### 4. Confirm each monitor actually reacts

Do not skip this. A monitor that was never proven to go red is not monitoring
anything. Break each check, watch Uptimerobot report Down, then restore it:

```bash
# Cron
drush sset system.cron_last 1          # expect Down within one interval
drush cron                             # expect Up

# Drush heartbeat
drush state:delete logs_monitoring.drush_last
drush logs-monitoring:heartbeat

# Logs
echo "Uncaught PHP Exception: test" >> /var/log/php_error.log
```

You can check the code yourself without waiting for a poll:

```bash
curl -s -o /dev/null -w '%{http_code}\n' https://example.com/admin/reports/monitoring/cron
```

### Notes

- **Three monitors per site** adds up against the free plan's 50-monitor cap. If
  that bites, drop the logs monitor last — it is the one whose failures usually
  also show up in other tooling.
- **A CDN or reverse proxy in front of Drupal** must not cache these. The
  responses send `Cache-Control: no-store`, but verify it end to end: a cached
  200 would keep reassuring you after the site broke.
- **`automated_cron`** instead of a real crontab means cron only runs when
  someone visits the site. On a low-traffic site the cron monitor will go red
  during quiet periods with nothing actually broken — either raise the max age
  or move to a real crontab entry.

##### Inspecting and testing

```bash
# What was last recorded.
drush state:get logs_monitoring.drush_last --format=yaml

# Simulate a dead Drush: delete the heartbeat, endpoint answers 503 "never".
drush state:delete logs_monitoring.drush_last

# Simulate a stale heartbeat: backdate it beyond the threshold.
drush state:set logs_monitoring.drush_last 1 --input-format=integer

# Run the checks without touching state, e.g. against a read-only replica.
drush logs-monitoring:heartbeat --no-state
```

A bare integer is accepted as a heartbeat, which is why the `state:set` line
above works for testing.
