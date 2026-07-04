# Custom Careers Domains (CNAME) — Ops Runbook

A client can serve their careers page on their own domain (e.g.
`careers.calengsol.com`) instead of the shared link
(`https://marketing.avivahealthcare.org/careers/{slug}`). Their domain stays in
the address bar — there is **no redirect** to the platform host.

## How it works

- `businesses.careers_domain` (nullable, unique) stores the bare hostname for a
  tenant. It lives on `businesses` (not `business_profiles`) because a DNS host
  maps 1:1 to a tenant exactly like `slug` does, and the routing middleware
  resolves a `Business`, not a content profile.
- `App\Http\Middleware\ResolveCareersDomain` is an **early global middleware**
  (registered in `bootstrap/app.php` via `$middleware->prepend(...)`). Before
  routing it normalises the request Host (lower-case, strip `:port`, ignore
  `www.`), looks up the matching business (cached 300s, negatives cached too,
  self-healing on a stale id), and internally rewrites the request under the
  `_careers-domain` prefix. The dedicated routes in `routes/web.php`
  (`careers.domain.index` / `.show` / `.apply`) serve it via the normal `web`
  group (session / CSRF / throttle intact). `App\Http\Middleware\EnsureCareersDomain`
  (`careers-domain` alias) 404s any direct hit to `/_careers-domain/*` that was
  not tagged by the rewrite.
- The careers Blade views build every link/form from a `$careersBase` variable,
  so a request on the client domain keeps all navigation on that same host.

## Operator: set the domain

1. Open the client's tenant page: `/admin/tenants/{business}`.
2. In **Careers domain**, enter the bare hostname (e.g. `careers.theircompany.com`)
   and save. Scheme / path / port / `www.` are stripped automatically; the value
   is validated as a hostname and enforced unique across tenants. Clear the field
   to revert the client to the shared link. Saving busts the routing cache
   immediately.

## DNS + SSL setup (per client)

1. **CNAME** — in the client's domain registrar / DNS, add:

   ```
   careers.theircompany.com.  CNAME  marketing.avivahealthcare.org.
   ```

   (Use whatever the platform's public host is — the tenant page shows it,
   derived from `APP_URL`.)

2. **SSL** — in CyberPanel:
   - Add the domain (or as a child domain / website) so Apache/OpenLiteSpeed
     answers for that Host.
   - Issue a Let's Encrypt certificate for it (SSL → Manage SSL → Issue).
   - Confirm the vhost forwards to the same app document root as the main site.

3. Once DNS has propagated and the certificate is live, the client's careers page
   loads at `https://careers.theircompany.com` — their domain in the address bar,
   applications flowing into the same pipeline as the shared link.

## Troubleshooting

- **Shows the marketing dashboard / redirects to `/dashboard`** — the Host did not
  match a `careers_domain`. Re-check the exact hostname saved on the tenant, and
  that the CNAME resolves to the platform host.
- **Change not taking effect** — the mapping is cached 300s. Re-saving the domain
  in the operator console busts it instantly; otherwise wait out the TTL.
- **404 on `/_careers-domain/...`** — that internal prefix is not meant to be hit
  directly; it only serves rewritten careers-domain requests.
