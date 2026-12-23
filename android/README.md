# PostPilot Android app

A thin native wrapper around the live web app
(`https://postpilot.easi7.in`) in a WebView — every feature here is
whatever the web app currently has, since it's the same site rendered
in an app shell rather than a separately maintained native
reimplementation. The native-only parts are: persistent login
(cookies), file upload support for New Post / the "Upload for AI" page
(`<input type="file">` does nothing in a WebView without it), file
downloads, and back-button navigation.

## Building

This isn't meant to be built on every commit — see
`.github/workflows/android-release.yml` for why and how the GitHub
Actions build is gated. Locally, with the Android SDK installed:

```
cd android
gradle assembleRelease   # or assembleDebug for an unsigned dev build
```

Point a local/dev build at something other than production:

```
gradle assembleDebug -PappBaseUrl=http://10.0.2.2:8099
```

(`10.0.2.2` is the Android emulator's address for your host machine's
`localhost` — this only works on a *debug* build; see
`app/src/main/res/xml/network_security_config.xml` for why release
builds can't do this.)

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
