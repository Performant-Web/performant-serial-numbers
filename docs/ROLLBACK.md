# Rollback and removal

Performant Serial Numbers 0.1.0 is the first release. There is no earlier zip to go back to, so for 0.1.0 a rollback means deactivating the plugin and, if you want it gone, deleting it. Later releases will say here which zip to reinstall.

## Before you roll back

1. Decide whether you want to keep the serial numbers. Deleting the plugin removes them unless **Keep data on uninstall** is ticked.
2. To tick it, open WooCommerce → Serial Numbers and tick **Keep serial numbers when the plugin is deleted**. This setting is per site. It needs WooCommerce to be active, because without WooCommerce the screen under Tools has no switch.
3. Then deactivate the plugin, and install the zip you want.

## What deactivating does

Deactivating removes nothing from the database. It stops:

- the Serial numbers box on order edit screens;
- the Serial Numbers screen (and the Tools screen without WooCommerce);
- the REST routes the box uses;
- the Copy diagnostics block and the Site Health tests and information;
- the Export and Erase Personal Data tools for serial numbers;
- the `perfserial_lookup` filter. Callers that use it get `null`, which means the plugin is missing.

The plugin has no deactivation hook and no scheduled events, so there is nothing to clear on deactivation.

## What the plugin stores

On each site, the plugin stores:

| What | Where | Removed when the plugin is deleted |
| --- | --- | --- |
| Serial numbers, with their order links and status | table `{prefix}perfserial_serials` | Yes, unless Keep data is on |
| Table version | option `perfserial_db_version` (autoload off) | Yes, unless Keep data is on |
| Keep data setting | option `perfserial_keep_data` (autoload off) | Yes, unless Keep data is on |
| Count of lines short of serials, cached for an hour | transient `perfserial_short_lines` | Yes, unless Keep data is on |

It stores nothing in order meta, post meta, user meta or comments. It has no scheduled events and no log file.

## What deleting the plugin does

- **Keep data is off:** the table, both options and the transient are removed on every site of a network.
- **Keep data is on, on a site:** that site keeps its table, options and transient. Other sites follow their own setting.
- **A network site is deleted:** its table is removed whatever its Keep data setting says, because the site itself is gone.

## Going back to an older release

Table changes so far are additive: version 1 only creates the table. Nothing in the plugin drops or changes serial data when it upgrades. A build with an older table version has not been tested against a database that a newer build has written to, so keep a copy of the database before you switch to an older build.
