# WP Schedule Monitor

**Current version: 1.0.1**

WP Schedule Monitor is a lightweight, open-source WordPress plugin that monitors scheduled posts and automatically recovers publications that WordPress has missed.

WordPress normally publishes scheduled posts through WP-Cron. In some situations, a scheduled post may remain unpublished after its scheduled time. This can occur even when an external server-side cron scheduler is operating correctly.

WP Schedule Monitor provides an additional safety net by independently checking for overdue scheduled posts and publishing them when necessary, using the official WordPress publishing function.

## Production experience

WP Schedule Monitor was developed in response to recurring missed scheduled publications on RegioOnline, a Dutch regional and national news platform operated by Regio Online Nederland.

As of 31 December 2026, the production dashboard showed:

- 17 successful recoveries in total
- 0 recorded failures
- 12 retained recovery records
- Recovery typically occurring approximately five minutes after the scheduled publication time

The difference between the cumulative recovery count and the retained log records is intentional. Five earlier records expired under the original 30-day log retention setting. The retention period has since been extended to 365 days.

Cumulative counters are maintained independently of log retention.

Version 1.0.1 is now operational in the RegioOnline production environment, running WordPress 7.2, PHP 8.3.38 and Redis object caching. Further production validation of the updated recovery mechanism is ongoing.

## Features

- Automatic monitoring of scheduled WordPress posts
- Detection and recovery of missed scheduled publications
- Preservation of the original scheduled publication time
- Automatic checks every five minutes
- Configurable safety margin
- Configurable maximum number of recoveries per check
- Manual check and recovery option
- Persistent cumulative recovery and failure counters
- Recovery log with filtering and CSV export
- Configurable log retention from 28 to 365 days
- Optional WordPress dashboard widget
- Diagnostic information for troubleshooting
- Automatic cleanup of expired log entries
- Database-based safeguards against concurrent recovery processes
- Compatible with normal WP-Cron operation and externally triggered WordPress cron

## What's new in version 1.0.1

This release focuses on reliability and concurrency protection.

- Atomic conditional database operations for expired process locks
- Owner-verified lock release
- Additional connection-scoped MySQL/MariaDB locking
- Protection against overlapping long-running monitoring processes
- Improved WordPress object-cache handling
- Lock ownership verification around publication
- Improved handling of database connection loss
- Safer plugin activation and version migration
- Preservation of existing settings, recovery logs and cumulative counters
- Extended technical documentation

No new database tables or external services are required.

## Development validation

Version 1.0.1 passed 38 integration and concurrency checks in an isolated test environment using:

- WordPress 6.8.13
- PHP 8.4.29
- MariaDB 11.8.9

Testing included concurrent PHP processes, expired locks, database reconnection, overlapping recovery runs, stale cache data and preservation of existing recovery statistics.

PHP syntax and installation package integrity were also verified.

Further testing across different WordPress versions, database configurations and persistent object-cache implementations is welcome.

## Download and installation

Download the latest installation ZIP from the
[Releases section](https://github.com/RegioOnline/wp-schedule-monitor/releases).

1. In WordPress, go to **Plugins → Add New Plugin → Upload Plugin**.
2. Select the installation ZIP and install it.
3. Activate **WP Schedule Monitor**.
4. Open **Schedule Monitor** in the WordPress administration menu.
5. Verify that monitoring is active and that the next check is scheduled.

No modification of WordPress core files is required.

Before upgrading from an earlier version, temporarily disable monitoring and allow any running recovery processes to finish. Replace the existing plugin without uninstalling it to preserve historical data.

## Default configuration

- Monitoring interval: 5 minutes
- Safety margin: 2 minutes
- Maximum recoveries per check: 20
- Log retention: 365 days

The plugin only records actual recovery attempts in its recovery log. Normal checks update the current status without creating unnecessary log entries.

## Languages

English is the default plugin language.

A complete Dutch (`nl_NL`) translation is included. WordPress automatically uses the appropriate translation based on the site's active locale.

## Scope and limitations

WP Schedule Monitor is intentionally focused on one task: providing an additional safety net for missed scheduled WordPress posts.

It is not intended to replace WordPress cron, external cron services, Action Scheduler or general-purpose job queues.

It monitors standard WordPress posts and does not diagnose the underlying cause of missed publications.

Its own monitoring event must still execute for recovery to take place.

## Technical documentation

Detailed information about the recovery mechanism, database locking, configuration, development history, validation and known limitations is available in the
[plugin readme](wp-schedule-monitor/readme.txt).

## Project origin and development

WP Schedule Monitor was initiated by Egbert van den Bosch, publisher of RegioOnline and owner of Regio Online Nederland.

The plugin was developed through a human-AI collaboration with OpenAI's ChatGPT, combining practical publishing experience, human decision-making, production testing and AI-assisted software engineering.

The project is non-commercial and is shared freely in the hope that it will help other WordPress users, publishers, developers and hosting providers.

## Reporting issues

Please use the
[Issues section](https://github.com/RegioOnline/wp-schedule-monitor/issues)
to report bugs, compatibility problems, suggestions or technical feedback.

When reporting a problem, please include the WordPress version, PHP version, plugin version and relevant diagnostic information whenever possible.

Feedback from different WordPress installations and hosting environments is welcome.

## License

WP Schedule Monitor is licensed under the GNU General Public License v2.0 (GPL-2.0).

## Contact

**Egbert van den Bosch**  
Regio Online Nederland  
https://regioonline.nl  
communicatie@regioonline.nl
