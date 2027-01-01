# Installing WCC with Docker

One of the two ways to install WCC. The other is a web server set up by hand, described in
[GETTING_STARTED.md](GETTING_STARTED.md). Both run the same application.

With Docker, the web server, PHP, the database and the PDF printer come ready in two containers. The same files work on
Linux and on Windows. No internet connection is needed, during installation or later.

---

## 1. What the server needs

| | Linux | Windows |
|---|---|---|
| Docker | Docker Engine with the compose plugin | Docker Desktop, set to Linux containers |
| Processor | 64-bit Intel or AMD | 64-bit Intel or AMD |
| Free disk space | 5 GB, plus your photos and documents | 5 GB, plus your photos and documents |
| Memory for WCC | 2 GB | 4 GB |
| Free ports | 80 and 443 | 80 and 443 |

**How many people?** WCC is set for about 150 people who work at the same time. For more, put their number into `.env` as
`WCC_WORKERS` (20 to 1000) and run the start script again. Each takes about 5 MB of memory, so 500 people need 2.5 GB for WCC
on top of the table's figure. Measured: with `WCC_WORKERS=512`, 500 people signed in within half a minute and worked; no page
failed and 95 of 100 came within 0.2 seconds.

Docker Desktop is free for small companies only; its own licence terms say who has to pay. Docker Engine on Linux is free.

On Windows, Docker Desktop starts when somebody signs in to the computer. WCC runs only while Docker Desktop runs, so for a
server that restarts by itself, Linux is the better choice.

## 2. Start it

Unpack the delivery into a folder that stays, for example `/opt/wcc` or `C:\wcc`. Then, in that folder:

Linux:

```
sudo sh start.sh
```

Windows, in PowerShell:

```
powershell -ExecutionPolicy Bypass -File .\start.ps1
```

The first start loads the images, writes the settings file `.env` with a new random database password, and lists the
addresses WCC answers on. Open one of them: a new site opens the setup wizard, described in GETTING_STARTED.md section 4.

If people use another name or address for the server, give all of them, so the certificate covers them:

```
sudo sh start.sh wcc.example.com,192.0.2.10
powershell -ExecutionPolicy Bypass -Command ".\start.ps1 -Hosts wcc.example.com,192.0.2.10"
```

**Give the server a fixed address**, in its own network settings or in the router. If its name or address changes later, run
the start script again with the new list, as above: WCC makes a new certificate from the same authority, so computers and phones
that trust it need nothing new.

**Keep a copy of `.env` somewhere else.** Without it the containers cannot be started again with your data.

## 3. HTTPS

WCC makes its own certificate authority and certificate on the first start. Browsers warn until a computer trusts it: on the
sign-in page choose **Download Security Certificate** and install it on each computer and phone.

To use a certificate from your own company instead:

```
docker compose cp my.crt app:/data/certs/wcc.crt
docker compose cp my.key app:/data/certs/wcc.key
docker compose exec app rm -f /data/certs/.own-ca
docker compose restart app
```

## 4. Backups

A backup is taken every day, and one before each update that changes the database. They are listed under **Admin panel -> Backup
& data**, where a backup can also be restored. They lie inside Docker, so copy them to another computer regularly, together with
the install key and the uploaded files:

```
docker compose cp app:/var/www/html/backups ./copy-backups
docker compose cp app:/var/www/html/uploads ./copy-uploads
docker compose cp app:/var/www/html/_doc ./copy-doc
docker compose cp app:/data/config ./copy-key
```

The backup and the key belong together: without the key, the encrypted fields in a backup cannot be read. Keep the key copy
private.

## 5. Moving to another server, or starting again after a loss

1. Install as in section 2, and go through the wizard as far as the administrator account.
2. Put the key and the files back, then restart:

   ```
   docker compose cp ./copy-key/. app:/data/config/
   docker compose cp ./copy-uploads/. app:/var/www/html/uploads/
   docker compose cp ./copy-doc/. app:/var/www/html/_doc/
   docker compose cp ./copy-backups/. app:/var/www/html/backups/
   docker compose restart app
   ```

3. Sign in, open **Admin panel -> Backup & data** and restore the newest backup. From then on the old accounts apply.

## 6. A newer version

Nothing updates by itself. Somebody brings the new delivery to the server.

- **You did not change WCC's code:** unpack the new delivery over the old folder; `.env` stays. Run the start script again. If
  the new version changes the database, WCC takes a backup first and then brings the database up to date. If that backup fails,
  nothing is changed. To have a backup in any case, take one yourself before you start (section 4).
- **You did:** do not run the start script yet. Load the new image with `docker load -i wcc-images.tar`, take the new files out
  of it (section 7, step 1), merge your changes into them (`docs/MERGE_GUIDE.md`, among those files), and build your image again.

## 7. Changing WCC

WCC is a base: change it to your needs. An AI agent beside you is strongly recommended, but not required. In a container the
program files belong to the image, so a changed WCC is an image of your own. No internet connection is needed for this either.

1. Take the program files out of the image. This copy holds no data of your site:

   ```
   docker create --name wcc-files wcc:ob1.5.0
   docker cp wcc-files:/var/www/html ./wcc-code
   docker rm wcc-files
   ```

   Keep a second, unchanged copy: the next merge needs it.
2. Change the files in `wcc-code`. Start with its `AGENTS.md`.
3. Put a file named `Dockerfile` beside the folder `wcc-code`:

   ```
   FROM wcc:ob1.5.0
   RUN find /var/www/html -mindepth 1 -delete
   COPY wcc-code/ /var/www/html/
   RUN cd /var/www/html && chmod -R a+rX,go-w . && chown -R www-data:www-data uploads _doc backups reports ppr-exports
   ```

4. Build your image, and try it on another computer first:

   ```
   docker build -t wcc:site .
   ```

5. Bring it to the server as a file. The first line is for the computer where you built it, the second for the server:

   ```
   docker save -o wcc-site.tar wcc:site
   docker load -i wcc-site.tar
   ```

6. On the server, add the line `WCC_IMAGE=wcc:site` to `.env` and run the start script. If your change brought a migration, WCC
   takes a backup and applies it.

**Going back:** remove the line from `.env` and run the start script again. A migration stays in the database; if it is in the
way, restore the backup taken before it.

## 8. Everyday commands

Run them in the folder with `compose.yml`.

| | |
|---|---|
| Is it running? | `docker compose ps` |
| What does it say? | `docker compose logs --tail 50 app` |
| Stop | `docker compose stop` |
| Start | the start script |

**Never run `docker compose down -v`.** The `-v` deletes the database, the uploads, the key and the backups.

The timed tasks (backups, preventive maintenance, monthly PTO) run by themselves. Section 8 of GETTING_STARTED.md is not needed.

The ports, the number of people and the database's memory can be changed in `.env`; run the start script afterwards.
