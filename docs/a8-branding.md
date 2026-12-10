# A8 Time - Solidtime branding

The web app, authentication pages, admin panel, mail header, browser icons, and
install manifest use the ADVOC8 time logo and clock speech bubble icon.
`APP_NAME` controls the runtime page title; `MAIL_FROM_NAME` controls the sender name.
Set both on the web, worker, and scheduler services.

## Public assets

- `/public-files/` — download page
- `/public-files/branding/advoc8-time-logo.png` — full logo
- `/public-files/branding/a8-time-icon.png` — icon
- `/public-files/branding/favicon.ico` — browser icon

Railway does not support anonymous public buckets. The app serves bundled public
copies of these assets. On HTTP container startup, `docker/railway/sync-branding.php`
uploads the same assets under `branding/` in the `public-files` bucket and verifies
each one by downloading it and comparing SHA-256. No bucket listing or arbitrary
object download is exposed. The separate private application storage is unchanged.

Configure the HTTP service with Railway references:

```
PUBLIC_ASSETS_BUCKET=${{public-files.BUCKET}}
PUBLIC_ASSETS_REGION=${{public-files.REGION}}
PUBLIC_ASSETS_ENDPOINT=${{public-files.ENDPOINT}}
PUBLIC_ASSETS_ACCESS_KEY_ID=${{public-files.ACCESS_KEY_ID}}
PUBLIC_ASSETS_SECRET_ACCESS_KEY=${{public-files.SECRET_ACCESS_KEY}}
```

Successful startup logs `[branding] uploaded and verified 11 assets in public-files`.
If the sync fails, the application still serves bundled public assets and logs a
warning without signed URLs or credentials. Redeploy to retry the sync.
