# Installing WCC OB1.5.0

Download the files from the [release page](../../releases/latest), not with "Code → Download ZIP": the repository also
holds the phone app's source, which has no place on a web server.

Two ways, the same WCC. Pick one.

## A. Docker, everything included (Linux or Windows)

You need Docker (Docker Engine with the compose plugin, or Docker Desktop) on a 64-bit Intel or AMD computer.

1. Download `WCC_1.5_DKR_IMG.zip` and unpack it into a folder that stays, for example `/opt/wcc` or `C:\wcc`.
2. In that folder, start it.

   Linux:

   ```
   sudo sh start.sh
   ```

   Windows, in PowerShell:

   ```
   powershell -ExecutionPolicy Bypass -File .\start.ps1
   ```

3. Open one of the addresses it lists. The setup wizard does the rest.

Once downloaded, it needs no internet. More: [docs/DOCKER.md](docs/DOCKER.md).

## B. Your own web server, such as XAMPP

You need Apache 2.4, PHP 8.4 or 8.2, MariaDB 10.4 or newer (not MySQL), and HTTPS.

1. Download `WCC_OB1.5.zip` and copy its contents into the web folder (on XAMPP: `C:\xampp\htdocs`).
2. Create an empty database with an account of its own.
3. Open `https://<your server>/`. The setup wizard does the rest.

Every step, with the commands: [docs/GETTING_STARTED.md](docs/GETTING_STARTED.md). HTTPS in a plant without internet:
[docs/LOCAL_HTTPS_SETUP.md](docs/LOCAL_HTTPS_SETUP.md).

## The phone app

1. Download `WCC_OB1.5_COMP_APP.zip`, unpack it and copy `WCC-Companion-OB1.5.0.apk` to the phone.
2. **If the phone has the OB1.0 app, send its unsent work first, then uninstall it.** The new app is signed with
   another key, so Android refuses to install it over the old one.
3. Open the file on the phone and allow the installation. Android 7.0 or newer.
4. In WCC on a computer: **My Profile → Companion app → Pair a phone**. Scan the code with the app.

The phone needs to reach your WCC server over HTTPS. Without a connection, work is kept on the phone and sent later.

## Check a download

`SHA256SUMS.txt` on the release page lists the checksum of each file. In PowerShell:

```
Get-FileHash .\WCC_OB1.5.zip
```

## Coming from OB1.0

OB1.5.0 is a new installation. It does not convert an OB1.0 database. Keep the old one until you no longer need its history.
