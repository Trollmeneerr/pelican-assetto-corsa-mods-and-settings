# Assetto Corsa Mods & Server Settings

A Pelican plugin for **Assetto Corsa** servers that lets you add mods and set up your server from the panel. You don't need to edit files or use FTP.

## What you can do

- **Add cars, tracks, skins and weather mods.** Drag a zip or a folder onto the page. Before anything is installed, you see what was found and choose what to keep.
- **See and manage installed content** with preview images, search, and delete buttons.
- **Set up your server** on one page: server name, password, track, which cars are on the grid, weather and time of day, rain, AI traffic and server add-ons.
- **Check that your server is ready.** A checklist shows what will stop the server from starting, with a link to fix each problem.
- **Let players download missing content.** Players who don't have a car, skin, track or weather the server uses get a download button in Content Manager. The files come from your own storage bucket (see "Download links" below).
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

## Download links for players

If you keep your Assetto Corsa content in an S3-compatible storage bucket (AWS S3, MinIO, RustFS, Cloudflare R2 and others), the plugin can give players a download button in Content Manager for anything they are missing.

**How it works:** the plugin looks in the bucket for the cars, skins, track and weather your server uses. It makes one zip of each and saves the zips in a separate folder in the same bucket. Then it tells the server where players can download them. When you change the track, cars or weather, the links update by themselves.

**Setting it up:**

1. Put your content in the bucket the same way as in the game: a `cars/`, `tracks/` and `weather/` folder, either at the top of the bucket or inside a `content/` folder. Ready-made zips also work, for example `cars/my_car.zip`.
2. In Pelican, open **Admin → Plugins**, open this plugin's **Settings** and fill in your bucket details. For safety, use a storage key that can only read this bucket and write its packages folder, not your main admin key.
3. Choose how players download:
   - If your storage has a public web address, fill in **Public storage URL** with the web address of the bucket (for example `https://s3.example.com/my-bucket`) and turn on **Make the packages folder publicly downloadable**. Only the zips folder becomes public. The rest of your bucket stays private, and nobody can list its files.
   - If your storage isn't reachable from the internet, leave **Public storage URL** empty. Players then download through the panel, using a secret link for each server.
4. On your server, open **Download links**, choose **More → Turn download links on**, and wait for the first scan. Big tracks can take a while the first time.
5. Restart the server when the page asks you to.

The page lists everything the server uses. Items marked **Not in bucket** are on your server but missing from the bucket: upload them to the bucket and scan again.

> **About weather:** Content Manager downloads missing cars, skins and the track by itself. The AssettoServer software doesn't pass weather on to Content Manager, so weather download links appear in the server's description in Content Manager instead.

## Who can use it

Server owners and admins can use everything. Subusers need the matching server permissions: **read files** to see the pages, **create** and **update files** to install mods and change settings, **delete files** to remove mods, and **restart** to restart the server.
