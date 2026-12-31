=== WP Schedule Monitor ===
Contributors: egbertvandenbosch
Tags: scheduled posts, missed schedule, cron, publishing, recovery
Requires at least: 6.5
Tested up to: 7.1
Requires PHP: 8.0
Stable tag: 1.0.1
License: GPLv2

Monitors missed scheduled WordPress posts and safely recovers them.

WP Schedule Monitor was initiated by Egbert van den Bosch / Regio Online Nederland and developed as a human-AI collaboration with OpenAI's ChatGPT.

== Core behaviour ==
* Checks every five minutes.
* Only selects expired future posts after the configured safety margin.
* Rechecks status and GMT publication time immediately before recovery.
* Uses the official WordPress function wp_publish_post().
* Verifies the final post status after publishing.
* Uses a run lock and per-post locks to prevent concurrent monitor recovery actions, including checks that outlast the lock lease.
* Stores recovery attempts for at least 28 days; the default is 365 days.

== How the recovery mechanism works ==
WordPress normally publishes scheduled posts through individual publish_future_post events. A functioning server-side cron scheduler does not necessarily guarantee that every individual publication event remains available or executes successfully.

WP Schedule Monitor provides a separate recovery check within WordPress. It queries standard posts with the future status and a valid GMT publication date older than the configured safety margin. Candidates are processed oldest first, up to the configured batch limit. It does not depend on the original publication event being present.

The monitor uses a run lock and individual post locks, refreshes the candidate from WordPress after acquiring its lock, rechecks the post status and scheduled GMT date, verifies lock ownership before calling wp_publish_post(), and verifies the resulting publication status. The normal WordPress publishing hooks still run. These safeguards reduce duplicate recovery risks but do not guarantee exclusive execution against other publishing processes.

The dashboard shows monitoring health, last and next checks, last recovery, cumulative recovery and failure counts, and retained recovery records. The log can be filtered and exported as CSV. Settings include automatic monitoring, safety margin, batch size, retention and the optional dashboard widget. Manual checks are also available.

The plugin is a recovery layer, not a replacement for WP-Cron or a server scheduler. Its own recurring check must still execute. It does not diagnose why the original publication event was missed.

== Database locking and recovery safety ==
Version 1.0.1 uses two complementary safeguards. A database named lock (MySQL/MariaDB GET_LOCK with zero wait) serializes monitor runs and individual post recoveries on the same database server. Its lifetime follows the database connection, not a short timer. Database option rows retain the existing token and expiration format: four minutes for a run and ten minutes for a post. Expired rows are replaced with a single conditional UPDATE; new rows use a unique-key-protected INSERT, and release uses a conditional DELETE that checks the exact stored token and database session. No worker may remove a successor's lock merely because an earlier lease expired.

Lock reads bypass WordPress option caches, including persistent object caches such as Redis. Changed option entries and the negative option cache are invalidated through the WordPress cache API; the alloptions cache is invalidated when replacing a potentially autoloaded legacy row. The database, not the cache, determines ownership. Lock options are not autoloaded.

An active 1.0.1 process continues to hold its database mutex even if its option lease expires. On normal exit the lock is released; if the database connection ends unexpectedly, the server releases its mutex and an abandoned option row can be replaced after its remaining lease expires. Ownership is checked before publication and after the publishing call; a worker that loses the lock does not intentionally start another recovery or overwrite a successor's cumulative status.

This is not a transactional guarantee for the entire WordPress publishing process. WordPress core, editors and other plugins do not participate in this monitor's locks. An interrupted or reconnected database session during publishing hooks can leave a post published without a corresponding recovery log or counter update. Nothing in this release automatically republishes a post already marked published.

The upgrade shares the run lock and does not clear another worker's lock. Version 1.0.1 does not change the 1.0 database schema, settings, retention, recovery history, cumulative statistics or existing cron event during its version migration. An existing unexpired legacy lock is respected. Version 1.0 processes do not use the new database mutex, so stop and drain old recovery processes before replacing or rolling back plugin files (see installation below).

== Languages ==
* English is the source and default plugin language.
* A complete Dutch (nl_NL) translation is included.
* WordPress automatically uses the translation that matches the site's active locale.

== 1.0.1 ==
* Replaces expired run and per-post locks with atomic conditional database writes, and releases only the exact owned lock.
* Adds database connection-scoped mutual exclusion to prevent overlap when a live process outlasts its option lease.
* Avoids stale WordPress/Redis option-cache decisions and invalidates affected cache entries.
* Checks lock ownership around publication and before updating run statistics; a lost connection stops further recovery work.
* Serializes activation and migration with monitor runs; no unconditional run-lock deletion during upgrade or deactivation.
* Preserves existing settings, cumulative counters, log records, recovery behaviour, translations, author information and license.
* Expands technical documentation and production observations.

== 1.0 ==
* First release, preserving the public beta project metadata and GPL-2.0 license.
* Displays persistent cumulative recovery and failure counters on the main screen and dashboard widget. Total failures include internal check failures.
* Log filter counts reflect retained records; clearing or expiring log records does not reset cumulative counters.
* Default log retention is 365 days. Existing installations migrate to 365 days once; retention remains configurable from 28 to 365 days.
* Previously expired records cannot be restored by this update. The screen displays up to 250 records; CSV exports all retained records.
* The recovery engine is unchanged.

== Beta 0.4.1-beta.3 ==
* Prepares the plugin for broader external beta testing.
* Keeps English as the default language and includes the complete Dutch translation.
* Updates the plugin and support links to the public GitHub project and issue tracker.
* Aligns package metadata with the GPL-2.0 license used by the public repository.
* Adds an Update URI to reduce the risk of accidental updates from an unrelated plugin source.
* Updates production validation notes from two to five confirmed automatic recoveries.

== Beta 0.4.1-beta.2 ==
* Protects every CSV cell against spreadsheet formula injection.
* Moves cron and schema self-repair from admin-only requests to normal WordPress initialization.
* Adds a throttled runtime check that recreates the recovery log table if it is missing.
* Checks scheduling and database operation results and records safe internal diagnostics.
* Preserves a previously disabled monitoring setting when the plugin is reactivated.
* Uses atomic WordPress option locks instead of non-atomic transient locks for runs and individual posts.
* Retries a failed log insert once after repairing the log table.
* Falls back from TRUNCATE to DELETE when clearing the log.
* Keeps raw exception and database details out of the UI and CSV; technical details are written to the PHP error log only when WP_DEBUG is enabled.
* Marks the monitor unhealthy when the most recent check failed.
* Removes the redundant explicit post-cache clear because wp_publish_post() already performs it.

== Beta 0.4.1 ==
* Aligns the internal WordPress cron event to whole five-minute marks.
* Removes seconds from Last check and Next check on the main interface.
* Keeps exact timestamps internally and in detailed logs for diagnostics.
* Adds a small version-aware migration that realigns the existing event once after updating.
* No Plesk or server cron changes are required.

== Beta 0.4.0 ==
* Status, last check, next check, last recovery and recovery counts refresh automatically every 30 seconds.
* Automatic refresh only updates monitor information and never touches unsaved settings.
* Moved the technical operation explanation out of the main plugin page and into this readme.
* The recovery engine remains unchanged from beta 0.3.0.

== Beta 0.3.0 ==
* New health status based on the most recent successful check.
* Removed the growing check counter from the main interface.
* Clickable Recovered and Failed counts open a filtered recovery log.
* Added WordPress-style log filters and result labels.
* Added CSV log export.
* Added diagnostics.
* Added an optional WordPress dashboard widget.
* Removed the slogan and pre-install advice from the installed plugin screen.
* Data removal on uninstall is now opt-in rather than enabled by default.

== Project origin and development ==
WP Schedule Monitor was initiated by Egbert van den Bosch of Regio Online Nederland in response to recurring real-world failures of scheduled WordPress posts to publish as intended.

The plugin was developed collaboratively by Egbert van den Bosch using OpenAI's ChatGPT. Egbert defined the real-world problem, functional requirements, operational decisions, testing and production validation. ChatGPT contributed substantially to the technical architecture, PHP implementation, safeguards, user-interface development, debugging and documentation.

The resulting software is a human-AI collaborative development project combining practical publishing experience, human decision-making and AI-assisted software engineering.

== Production validation ==
The core recovery path has now completed five confirmed automatic recoveries in the Regio Online Nederland production environment, with zero recorded failed recovery attempts.

Recorded production recoveries:
* 14 August 2026 — scheduled 10:00:00, recovered 10:05:05.
* 31 August 2026 — scheduled 16:00:00, recovered 16:05:13.
* 4 September 2026 — scheduled 14:00:00, recovered 14:05:13.
* 9 September 2026 — scheduled 21:00:00, recovered 21:05:14.
* 11 September 2026 — scheduled 14:00:00, recovered 14:05:15.

All five recovered posts were independently confirmed as published. The results demonstrate repeatable operation of the core missed-schedule detection and recovery path in the original production environment. They do not claim validation under every possible WordPress, hosting, cron, caching or failure condition. On 11 December 2026, the production dashboard displayed 10 cumulative recoveries and zero recorded failures, with five retained log entries. This confirms the cumulative display in the modified beta build, not independent verification of every recovery or validation of the final 1.0 package. External compatibility testing remains valuable.

On 31 December 2026, the RegioOnline production dashboard displayed 17 cumulative successful recoveries and zero recorded failures, with 12 retained recovery records. Five earlier records had expired under the original 30-day retention setting. The retention period has since been extended to 365 days. Expiration removes log records but does not reduce the cumulative counters. These figures are dashboard observations, not independent verification of every recovery.

Production experience with the earlier plugin includes WordPress 7.2. More recoveries were observed in December, but a causal relationship with the WordPress update has not been established. The Tested up to header remains at 7.1 pending dedicated compatibility validation of the distributed package under 7.2.

== Version 1.0.1 development validation ==
Local integration tests used WordPress 6.8.13, PHP 8.4.29 and MariaDB 11.8.9, with an isolated database. Checks covered activation, the 1.0 upgrade, settings and log preservation, cumulative counter updates, overdue-post selection, disabled and manual monitoring, stale option cache, expired lock takeover, incorrect-token release, conditional release after a row replacement, deferred upgrade, deactivation, multiple independent PHP processes, live execution beyond lease expiry, abandoned locks, reconnection, and competing recovery runs with normal WordPress publishing hooks. PHP syntax and package integrity were also checked.

These are development tests, not validation of 1.0.1 on the RegioOnline production server. The built-in WordPress object cache was tested with deliberately stale option data. A real Redis persistent-cache installation, PHP 8.3, MySQL (as distinct from MariaDB), and WordPress 7.2 have not been independently tested with 1.0.1 here. The Tested up to header is unchanged.

== Scope and limitations ==
* This release monitors standard WordPress posts only (post_type post with post_status future). Pages, custom post types and custom statuses are not included.
* It is a recovery safety net and does not fix or diagnose the root cause of a missed schedule.
* It still depends on WP-Cron, site traffic or an external cron request to run WordPress cron. It cannot guarantee publication at the exact scheduled second.
* The safety margin, five-minute interval and batch limit mean recovery may take several minutes and a large backlog may require multiple checks.
* Publishing runs the normal WordPress hooks. Other plugins attached to those hooks can affect performance or behaviour.
* The locking mechanism requires a MySQL/MariaDB server that supports connection-scoped named locks and a stable WordPress database session. Database proxies, read/write splitting, persistent connection reuse, multi-primary and failover architectures need dedicated testing. If lock ownership cannot be established, the monitor does not proceed with recovery.
* Multisite network activation and unusual third-party scheduling systems have not yet been validated.
* It does not send notifications or automatically roll back a publication.

== Installation and testing ==
Create a current database and website backup before installation. Test this release on staging or a non-critical site when possible. After installation, verify the WordPress dashboard, frontend, scheduled publishing and PHP error log.

For an upgrade or rollback across versions 1.0 and 1.0.1, disable automatic monitoring in Schedule Monitor and ensure no existing manual or automatic monitor request is still running. Do not rely solely on the four-minute expiry to establish that an old PHP process has ended. Once outstanding requests have completed, replace the plugin files without uninstalling the plugin or deleting its data. Re-enable monitoring after confirming the version and the existing settings. No changes to server cron or Plesk are required.

Install the ZIP through Plugins > Add New Plugin > Upload Plugin, activate WP Schedule Monitor, then open Schedule Monitor in the WordPress administration menu and confirm that monitoring is active and a next check is scheduled.

== Reporting issues ==
Please report bugs, compatibility problems and technical feedback through the public GitHub issue tracker:
https://github.com/RegioOnline/wp-schedule-monitor/issues

For a useful bug report, include the plugin version, WordPress version, PHP version, site timezone and the relevant recovery-log or diagnostic information whenever possible.

== Support ==
Project: https://github.com/RegioOnline/wp-schedule-monitor
Issues: https://github.com/RegioOnline/wp-schedule-monitor/issues
Email: communicatie@regioonline.nl
