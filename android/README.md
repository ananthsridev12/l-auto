# PostPilot Android app

A **native** Android app (Jetpack Compose UI, Kotlin) — not a WebView
wrapper. It talks to the same OAuth 2.1+PKCE server and `/mcp`
JSON-RPC API built for the Claude/ChatGPT connector
(`includes/oauth_server.php`, `includes/mcp_server.php`,
`includes/mcp_tools.php`), rather than a separate REST API, since that
surface already covers login and every core posting operation.

## What's native today vs. not yet

**Native now:** login (OAuth 2.1 + PKCE via Chrome Custom Tabs, RFC
8252 "OAuth for Native Apps"), post list, create a post (any platform,
caption + an optional single image), post detail (post now / delete /
reschedule). All real Compose screens calling the real API — nothing
here renders a web page.

**Not built yet** (would need either a native screen added for an
MCP tool that already exists, or new server-side API work first — see
the project's own `mcp_tools.php` for what's already callable):
Blog Studio, Content Pillars/Collections/Link Tracking (API exists,
no screens yet), video posts, multi-image carousels, Content Calendar,
News Studio, the full Knowledge Hub, Settings, Engagement. Each is a
bounded, addable slice rather than a rewrite — most of the backend
work for Blog Studio/Collections/Link Tracking is already done.

## How the login flow works

1. App registers itself with the server once per install (RFC 7591
   Dynamic Client Registration, `token_endpoint_auth_method: "none"`
   — a native app can't keep a client secret confidential, so there
   isn't one to manage).
2. Opens `/oauth/authorize` in a Chrome Custom Tab with a PKCE
   `code_challenge` — the user logs in and approves in their own
   browser context, not an in-app WebView (this is the RFC
   8252-recommended approach: the server never has to trust this
   app's own code with the user's password).
3. The server redirects to `com.easi7.postpilot://oauth/callback?code=...`
   — a custom URI scheme the app registers in its manifest as an
   intent-filter, which Android routes back into the app.
4. App exchanges the code + PKCE `code_verifier` for an access token
   at `/oauth/token`, and stores it in `EncryptedSharedPreferences`
   (Android Keystore-backed).
5. Every subsequent screen just calls `/mcp` with
   `Authorization: Bearer <token>` — no refresh token exists (the
   server doesn't issue one), so this token is valid until the user
   logs out in the app or revokes it from the website's Accounts page.

`includes/oauth_server.php`'s redirect-URI allowlist had to be
extended with one explicit, hardcoded entry
(`OAUTH_NATIVE_APP_SCHEME = 'com.easi7.postpilot'`) for this — it
previously only accepted `https://` or `http://localhost` redirects,
which no native app's custom-scheme callback can ever be.

## Building

```
cd android
gradle assembleRelease   # or assembleDebug for an unsigned dev build
```

Point a local/dev build at something other than production:

```
gradle assembleDebug -PappBaseUrl=http://10.0.2.2:8099
```

(`10.0.2.2` is the Android emulator's address for your host machine's
`localhost` — only works on a *debug* build; see
`app/src/main/res/xml/network_security_config.xml` for why release
builds can't do this.)

This isn't meant to be built on every commit — see
`.github/workflows/android-release.yml` for why and how the GitHub
Actions build is gated (tag pushes or manual dispatch only).

## Setting up signing for the GitHub Actions build

The release workflow produces an **unsigned** APK until you add these
four repository secrets (GitHub repo → Settings → Secrets and
variables → Actions → "New repository secret"). An unsigned APK builds
fine but Android refuses to install it on a real device, so this step
is required before the workflow's output is actually usable:

| Secret name | What goes in it |
|---|---|
| `ANDROID_KEYSTORE_BASE64` | Your keystore file, base64-encoded (see below) |
| `ANDROID_KEYSTORE_PASSWORD` | The keystore password you chose when generating it |
| `ANDROID_KEY_ALIAS` | The key alias you chose when generating it |
| `ANDROID_KEY_PASSWORD` | The key password you chose (often the same as the keystore password) |

### Generating the keystore (do this once, keep the file forever)

```
keytool -genkeypair -v \
  -keystore postpilot-release.keystore \
  -alias postpilot \
  -keyalg RSA -keysize 2048 -validity 10000
```

`keytool` will ask for a keystore password, your name/org details, and
confirm — pick a key password when prompted (press Enter to reuse the
keystore password).

**Keep `postpilot-release.keystore` somewhere safe and durable —
outside this repo, backed up.** Every future release has to be signed
with the *same* key, or the Play Store (and Android itself, for a
direct-install APK) will treat it as a different, incompatible app and
refuse to let users update in place. Losing this file means every
future release needs a new package identity.

### Turning it into the secret

```
base64 -w0 postpilot-release.keystore > postpilot-release.keystore.b64
```

Paste the contents of `postpilot-release.keystore.b64` as the
`ANDROID_KEYSTORE_BASE64` secret's value, and the alias/passwords you
used above as the other three secrets. Never commit the `.keystore`
file or its base64 form to the repo itself — secrets only.

## Releasing a new version

Tag the commit you want to ship and push the tag — this is the only
thing that triggers a real (non-manual) build:

```
git tag v1.2.0
git push origin v1.2.0
```

The workflow builds, signs (once the secrets above exist), and
attaches the signed APK to a new GitHub Release for that tag
automatically. For an ad hoc test build between tagged releases, use
the "Run workflow" button on the workflow's Actions page instead of
tagging — same minutes budget, so use it sparingly.
