# Translations

## Built-in

Bundled catalogues live in `resources/translations/{locale}/messages.yaml` (`en`, `de`).

## Via the web UI (recommended)

1. Sign in as **admin**
2. Open **Settings → Translations**
3. **Download** `en` or `de`
4. Edit the YAML (keep keys, translate values)
5. Upload with the target locale code (`de`, `fr`, …) — file **or** paste
6. The catalogue is reloaded in the running process immediately (no Docker restart)

Uploaded files are stored under the data volume as `data/translations/{locale}/messages.yaml` and override bundled strings for the same keys.

## Via the filesystem

Same path inside the container/volume. Register new locales by uploading; they appear in the language dropdown after restart.

## E-mail templates

Separate from UI translations: **Settings → E-mail templates** (placeholders like `{{reset_url}}`).
