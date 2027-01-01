# HTTPS for WCC on a plant network

WCC must be reached over HTTPS, so that passwords and the sign-in cookie travel encrypted. WCC sends every
`http://` address to `https://`. Desktop notices in the browser also need a certificate the browser trusts.

The server's certificate must:

- name every address that people and phones use for the server: its name, its IP address and `localhost`;
- be trusted by every PC and phone that opens WCC.

XAMPP's own certificate does neither: it names only `localhost`, and it expired years ago.

This guide makes a small certificate authority (CA) of your own with **mkcert**, issues the server a certificate
from it, and has each device trust the CA once. A later certificate from the same CA needs nothing new on the
devices.

The examples use the server name `WCC-SERVER` and the address `192.168.1.20`. Use your own: `hostname` and
`ipconfig` print them on Windows.

## 1. Give the server a fixed address

The address goes into the certificate. If it changes, every device warns again. Reserve the address for the server
on the router, or give the server a static address.

## 2. Make the CA

Download mkcert for your system from its releases page on GitHub (`FiloSottile/mkcert`). It is a single program:
keep it in a fixed folder. On the server, as the user who will look after the certificates, run:

```
mkcert -install
```

This makes the CA and lets this machine trust it. Windows asks whether to install the certificate: answer **Yes**.
`mkcert -CAROOT` prints the folder that holds the CA:

| File | What it is | Give it out? |
|---|---|---|
| `rootCA.pem` | the CA's public certificate | yes: every device needs it |
| `rootCA-key.pem` | the CA's private key | **never** |

Anyone who has `rootCA-key.pem` can make certificates that your devices trust for any website. Keep it on this
machine only: never in the web folder, on a share or on a phone.

## 3. Issue the server's certificate

Name every address the server is reached by:

```
mkcert -cert-file wcc.crt -key-file wcc.key localhost 127.0.0.1 WCC-SERVER 192.168.1.20
```

Check the names and the dates (on XAMPP, `openssl.exe` is in `C:\xampp\apache\bin`):

```
openssl x509 -in wcc.crt -noout -subject -dates -ext subjectAltName
```

The *Subject Alternative Name* must list every name and address. A mkcert certificate lasts two years and three
months: note its `notAfter` date.

## 4. Point Apache at it

On XAMPP, copy `wcc.crt` into `C:\xampp\apache\conf\ssl.crt\` and `wcc.key` into `C:\xampp\apache\conf\ssl.key\`.
Then set these lines in `C:\xampp\apache\conf\extra\httpd-ssl.conf`:

```apache
ServerName WCC-SERVER:443
SSLCertificateFile    "conf/ssl.crt/wcc.crt"
SSLCertificateKeyFile "conf/ssl.key/wcc.key"
```

Check the configuration before you restart, because a wrong path stops Apache from starting:

```
C:\xampp\apache\bin\httpd.exe -t
```

It must answer `Syntax OK`. Then restart Apache (on XAMPP: **Stop**, then **Start**, in the XAMPP Control Panel).

## 5. Offer the CA to the devices

Copy `rootCA.pem` into WCC's web folder and name it `cert.crt`. The **Download Security Certificate** link on the
sign-in page serves this file; until it is there, the link finds nothing. WCC's `.htaccess` lets this one file
through and refuses every other certificate and key file. Upgrading WCC does not touch `cert.crt`.

## 6. Trust the CA on each device

### Windows PCs

1. Open `https://<server>/login.php` and click **Download Security Certificate**.
2. Open `cert.crt` and choose **Install Certificate**.
3. Choose **Local Machine** (every user of this PC) or **Current User**.
4. Choose **Place all certificates in the following store**, then **Browse**, then **Trusted Root Certification
   Authorities**. Do not let Windows choose the store: it picks the wrong one and the warning stays.
5. Restart the browser. Edge and Chrome use the Windows store. If Firefox still warns, import the same file in
   Firefox: **Settings → Privacy & Security → Certificates → View Certificates → Authorities → Import**.

### Android phones and tablets, and the WCC companion app

1. Download `cert.crt` from the sign-in page.
2. Open **Settings → Security → Encryption & credentials → Install a certificate → CA certificate**, accept the
   warning and choose the file. The menu names differ a little between phone makers.

The companion app trusts the certificates its phone trusts, including a CA installed this way.

## 7. Check that it works

Check from a second device, by the server's LAN address: on the server itself, `localhost` can work while the LAN
address fails.

- The browser opens `https://192.168.1.20/`, and the server's name, with a padlock and no warning.
- On a Windows PC that trusts the CA, `curl --ssl-no-revoke -I https://192.168.1.20/login.php` succeeds. Windows'
  own `curl.exe` otherwise asks the CA whether the certificate was revoked, which a mkcert CA cannot answer, and
  fails with `CRYPT_E_NO_REVOCATION_CHECK` even when everything is right. `--ssl-no-revoke` skips only that
  question: the CA and the server's name are still checked. Do not add `-k`: it skips exactly the check you want.
- `https://192.168.1.20/cert.crt` downloads.
- The companion app connects to `https://192.168.1.20` without a certificate error.

## 8. What breaks it later

- **The address changes.** Every device warns again. Reserve the address, or issue a new certificate.
- **A new name or address.** A certificate cannot be extended: issue a new one with the full list of names, then
  restart Apache.
- **The certificate expires**, two years and three months after it was made. Put the date in a diary and issue a
  new one before then. A browser that has opened WCC with a trusted certificate keeps to HTTPS for 180 days: if the
  certificate then expires or stops matching, it shows an error that cannot be clicked past.
- **The machine that holds the CA is lost or rebuilt.** The CA goes with it. Make a new CA and a new certificate,
  and have every device trust the new `cert.crt`.
- **`rootCA-key.pem` gets out.** Make a new CA at once, remove the old one from every device, and have them trust
  the new one.
