# PPR Studio (retired)

The single-page PPR Studio was retired on 2026-10-14. Production Performance now runs on server-rendered pages under
`/_ppr/` (start page `/_ppr/index.php`); `ppr-studio/index.php` only answers old links with a permanent redirect to the
page that does the same job. Devices and integrations use the API (`/api/ppr/...`, REST v1 `/api/ppr/v1/...`); see
`api/REST.md` and the in-app manual at `/docs.php` (3.1 Pages, Production Performance).
