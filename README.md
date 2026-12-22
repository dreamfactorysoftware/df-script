## DreamFactory Script

> **Note:** This repository contains the scripting features of the DreamFactory platform. If you want the full DreamFactory platform, visit the main [DreamFactory repository](https://github.com/dreamfactorysoftware/dreamfactory).

## Overview

DreamFactory is a secure, self-hosted enterprise data access platform that provides governed API access to any data source, connecting enterprise applications and on-prem LLMs with role-based access and identity passthrough.

## Documentation

Documentation for the scripting features can be found on the [DreamFactory wiki](http://wiki.dreamfactory.com/DreamFactory/Features/Scripting).

## Installation

Edit your project’s composer.json to require the following package.

	“require”:{
		"dreamfactory/df-script": "~0.6.0"
	}

## Configuration

`DF_SCRIPTING_DISABLE` (config `df.scripting.disable`) turns off script engines for scripted services and event
scripts. It takes a list of names separated by commas or spaces, without regard to case:

| Value | Engines turned off |
|-------|--------------------|
| empty or not set (default) | none |
| `false`, `0`, `no` or `off` | none |
| `all` (anywhere in the list) | every engine |
| `true`, `1`, `yes` or `on` (as the whole value) | every engine, the same as `all` |
| `php` | PHP |
| `nodejs` | Node.js |
| `python` or `python3` | Python and Python3 |
| `python2` | Python (the `python` engine) only |

For example `DF_SCRIPTING_DISABLE=php,nodejs`. A name joined from others with `-` or `_` (e.g. `php-nodejs`) also
counts as each of them. `true`, `1`, `yes` and `on` mean `all` only when they are the whole value; inside a list they
are ignored like other unrecognized names, which are noted once in the log.

`all` turns off scripting entirely. A list turns off only the engines it names; the other engines keep working as
before.

With `all` (or `true`, `1`, `yes`, `on`), other packages also refuse service settings that start a program, load
native code or use files chosen in a service configuration. They answer 503 when the configuration is saved and when
the service runs:
- df-email: a mail command in a local email service configuration (the instance's default command is used);
- df-core and df-sqldb: SQLite database files outside the SQLite storage folder, and connection statements with
  `ATTACH` or `VACUUM INTO`;
- df-sqldb (MySQL, MariaDB, SingleStore): the driver options `PDO::MYSQL_ATTR_LOCAL_INFILE` and
  `PDO::MYSQL_ATTR_LOCAL_INFILE_DIRECTORY`;
- df-sqldb (PostgreSQL, AlloyDB) and df-aws (Redshift): host, port and SSL mode values with spaces, `;`, quotes or
  backslashes, and database, charset and application name values with quotes or backslashes;
- df-hana and df-trino: ODBC driver paths other than the installed driver (registered driver names still work);
  df-hana, df-databricks and df-trino: driver names and connection values with `;`, `{`, `}` or line breaks;
- df-snowflake: `;` in the hostname, account, database, schema, warehouse or role, and private key files other than
  a file in the storage folder;
- df-mongodb: the `autoEncryption` driver option;
- df-soap: the `typemap` and `classmap` options, and WSDLs other than http(s) URLs or files in `storage/wsdl`;
- df-rws and df-couchdb: URLs other than http and https, and cURL options that use files, sockets or engines of
  the instance, set the URL or protocols, or take a callback;
- df-bigquery: client options other than plain values, and credentials whose credential source reads a local file
  or runs a program;
- df-file: local file service root folders outside the storage folder;
- df-mcp-server: function tools, which are then not sent to the daemon and cannot be saved enabled.

See the README of each package. The setting is read for all of them by `DreamFactory\Core\Utility\ScriptingSetting`
in df-core.

While an engine is turned off:
- calls to scripted services using it, and API calls that trigger an active event script using it, answer 503;
  queued scripts of that engine are not run (see the note on queue workers below);
- a scripted service using it cannot be created or updated with a script configuration (503). A service created
  without a configuration is saved, but its calls answer 503 while the engine is off, and adding a configuration to it
  is refused the same way;
- an event script using it cannot be saved active (503), but it can be saved inactive;
- existing scripted services and event scripts using it can still be listed, viewed and deleted;
- `system/script_type` lists only the engines that are available.

Before turning an engine off, switch off or delete the event scripts that use it
(`GET /api/v2/system/event_script?filter=type="php"`), since an active one makes the API calls it is attached to
answer 503. If such a script is attached to the login endpoint (e.g. `system.admin.session.post.pre_process`), admins
cannot sign in until it is switched off. To recover, either remove the setting for a moment and switch the script off,
or set `is_active` to `0` for the script in the `event_script` table and run `php artisan cache:clear`.

A scripted service of a turned-off engine can be left as it is (its calls answer 503), deleted, or switched off with
`PATCH /api/v2/system/service/{id}` and `{"is_active": false}`. Saving its configuration is refused while the engine
is off.

PHP-FPM and cron usually do not pass the process environment on, so set the value in the `.env` file of the
installation, in double quotes if it contains spaces (e.g. `DF_SCRIPTING_DISABLE="php, nodejs"`), and run
`php artisan config:clear` after changing it. Queue workers read the setting when they start: restart them as well,
e.g. with `php artisan queue:restart`.

## Feedback and Contributions

* Feedback is welcome in the form of pull requests and/or issues.
* Contributions should generally follow the strategy outlined in ["Contributing to a project"](https://help.github.com/articles/fork-a-repo#contributing-to-a-project)
* All pull requests must be in a ["git flow"](https://github.com/nvie/gitflow) feature branch and formatted as [PSR-2 compliant](http://www.php-fig.org/psr/psr-2/) to be considered.

### License

This code is governed by a commercial license. To use it, you must follow refer to the LICENSE file.
