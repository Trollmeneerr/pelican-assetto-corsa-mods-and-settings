# Assetto Corsa Mods & Server Settings

A Pelican plugin for **Assetto Corsa** servers that lets you add mods and set up your server from the panel. You don't need to edit files or use FTP.

## What you can do

- **Add cars, tracks, skins and weather mods.** Drag a zip or a folder onto the page. Before anything is installed, you see what was found and choose what to keep. When a storage bucket is connected (see "Download links" below), the full mod is saved in the bucket for players to download, and the server only gets the few files it needs to run, which saves a lot of disk space.
- **See and manage installed content** with preview images and search. Tick several cars, tracks or weather at once and use the buttons above the list: add cars to the grid, take them off it, switch their download link, or delete them.
- **Set up your server** on one page: server name, password, track, which cars are on the grid, weather and time of day, rain, AI traffic and server add-ons.
- **Edit many grid slots at once.** On the *Cars & grid* tab, tick the slots you want and use **With selected** to change the slot type, duplicate or remove them. *Add cars* shows a list where you can tick as many cars as you like.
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

**How it works:** the plugin looks in the bucket for the cars, skins, track and weather your server uses and tells the server where players can download them. Your bucket stays exactly as it is: nothing is zipped ahead of time and nothing extra is stored. When a player downloads something, the panel sends it to them as a zip straight from the bucket. When you change the track, cars or weather, the links update by themselves.

**Setting it up:**

1. Put your content in the bucket the same way as in the game: a `cars/`, `tracks/` and `weather/` folder, either at the top of the bucket or inside a `content/` folder. Ready-made zips also work, for example `cars/my_car.zip`.
2. In Pelican, open **Admin → Plugins**, open this plugin's **Settings**, and fill in:
   - **Endpoint**: the address of your storage, for example `https://s3.example.com` (leave empty for AWS S3),
   - **Bucket**: the bucket with your content,
   - **Access key** and **Secret key**: a key that can read that bucket (a RustFS or MinIO username and password also work).

   Save. The plugin checks the bucket and finds everything else by itself.
3. On your server, open **Download links** and choose **More → Turn download links on**. The links are ready a few seconds later; restart the server so it starts handing them out.

The page lists everything the server uses. Items marked **Not in bucket** are on your server but missing from the bucket: upload them to the bucket and scan again.

### Using your local network

If the storage and the panel run on your own network, you can add their local addresses in the plugin's **Settings**. Nothing changes until you use them.

- **Endpoint on your local network**, for example `http://192.168.1.10:9000`. Turn on **Connect to the storage over the local network** and the panel reads and uploads mods directly, without going through the internet. Turn it off to go back to the normal endpoint; both stay saved.
- **Panel address on your local network**, for example `http://192.168.1.10:8080`. You can then choose per car, track or weather which download link players get. On **AC Content**, tick the items and choose **Use LAN link** or **Use public link**. To change everything the server uses, open **Download links** and use the **More** menu. Restart the server afterwards.

> **Good to know:** a LAN link only works for players on your own network. Keep the public link for everyone else.

> **About weather:** Content Manager downloads missing cars, skins and the track by itself. The AssettoServer software doesn't pass weather on to Content Manager, so weather download links appear in the server's description in Content Manager instead.

## Who can use it

Server owners and admins can use everything. Subusers need the matching server permissions: **read files** to see the pages, **create** and **update files** to install mods and change settings, **delete files** to remove mods, and **restart** to restart the server.
