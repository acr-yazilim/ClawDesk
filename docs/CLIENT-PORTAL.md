# Client Portals & Embeddable Widget

Give each client a dedicated request portal without granting access to your admin panel or other projects.

## Personal Portal Links

Create a portal inside any project (`Client Portals` tab). Each portal gets a secret token link:

```text
https://your-instance.example/portal/{clientKey}/p/{portalToken}
```

Unauthenticated token-less portal routes (`/portal/{clientKey}`) are intentionally disabled.

## Approval Gate

- Portal requests always store `portal_id`.
- By default, requests require **owner approval** before the desktop runner can see or execute them.
- Optional **per-portal auto-approve** is mutually exclusive with manual-only owner approval.
- Clients only see their own requests and statuses; `admin_note` and other clients' tasks are hidden.

## Embeddable Widget

When `allowed_origins` is configured (1–5 exact HTTPS origins without paths), the portal can be embedded via iframe:

```html
<iframe
  src="https://your-instance.example/embed/portal/{clientKey}/{portalToken}"
  style="width:100%;height:700px;border:0;"
></iframe>
```

The server responds with a strict `Content-Security-Policy: frame-ancestors ...` header listing only the portal's allowed origins.

## Private Task Images

Direct unsigned access to `/storage/*` returns `404`. Images attached to tasks are served exclusively through:

- Panel: `GET /api/admin/todos/{id}/images/{n}` (session auth)
- Portal: `GET /api/portal/{clientKey}/p/{portalToken}/todos/{id}/images/{n}` (portal token)
- Runner: `/storage/<path>?t=...&e=...&s=...` (60-minute signed URL issued by the runner API)
