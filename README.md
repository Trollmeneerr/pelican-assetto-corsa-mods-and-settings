# Assetto Corsa Mods & Server Settings

A Pelican plugin for **Assetto Corsa** servers that lets you add mods and set up your server from the panel. You don't need to edit files or use FTP.

## What you can do

- **Add cars, tracks, skins and weather mods.** Drag a zip or a folder onto the page. Before anything is installed, you see what was found and choose what to keep.
- **See and manage installed content** with preview images, search, and delete buttons.
- **Set up your server** on one page: server name, password, track, which cars are on the grid, weather and time of day, rain, AI traffic and server add-ons.
- **Check that your server is ready.** A checklist shows what will stop the server from starting, with a link to fix each problem.
- **Join or restart quickly.** Join through Content Manager, copy the join link, or restart the server.

Made for servers that use the *Assetto Corsa (Freeroam + AI)* egg. Other Assetto Corsa eggs work too; see "Settings for your setup" below.

## Install

You need admin access to your Pelican panel.

### Option 1: Install from a link (easiest)

1. In Pelican, open **Admin → Plugins**.
2. Click **Import from URL** and paste this link:
   ```
   https://github.com/Trollmeneerr/pelican-assetto-corsa-mods-and-settings/archive/refs/heads/main.zip
   ```
3. Find the plugin in the list, click **Install**, then **Enable**.

### Option 2: Install from a zip file

1. [**Download the latest release**](https://github.com/Trollmeneerr/pelican-assetto-corsa-mods-and-settings/releases/latest) and pick the `assetto-corsa-manager-v….zip` file under **Assets**.
2. In Pelican, open **Admin → Plugins** and click **Import from File**.
3. Pick the zip you downloaded (no need to unzip it).
4. Find the plugin in the list, click **Install**, then **Enable**.

> **Note:** 7-Zip must be installed on the machine that runs the panel so the plugin can unpack uploaded mods.

### Updating

Use the same steps with the newest version. Your settings are kept.

## Settings for your setup

Everything works without changes. If you need to adjust something, add these lines to the panel's `.env` file, then restart the panel.

| Setting | What it does | Default |
|---|---|---|
| `ACM_MAX_UPLOAD_GB` | Biggest mod upload allowed, in GB (unpacked). The panel machine needs about 2.5 times this much free disk space during an install. | `40` |
| `ACM_EGG_NAME_CONTAINS` | Servers whose egg name contains one of these words get the plugin's pages (comma-separated). | `assetto corsa` |
| `ACM_EGG_NAME_EXCLUDE` | Eggs whose name contains one of these words are skipped. | `competizione` |
| `ACM_STARTUP_CONTAINS` | Servers whose startup command contains one of these words also get the pages. | `assettoserver` |
| `ACM_EGG_IDS` | Egg IDs that always get the pages, e.g. `12,15`. | none |
| `ACM_STALE_HOURS` | Unfinished uploads are deleted after this many hours. | `24` |

## Who can use it

Server owners and admins can use everything. Subusers need the matching server permissions: **read files** to see the pages, **create** and **update files** to install mods and change settings, **delete files** to remove mods, and **restart** to restart the server.
