# Testing Preview Features (`next` / Nightly Channel)

AiPBX develops and stabilizes new features on the `next` branch during the week and publishes a tagged **Stable** release (`main`, `vX.Y.Z`) every **Friday**.

If you want to test upcoming features (such as WhatsApp/Telegram mobile inbox updates, new Auto Dialer features, or portal improvements) before Friday's release, you can opt into the **Nightly (`next`)** channel on a test or staging server.

> [!WARNING]
> Always take a backup before switching to `next`. Pre-release builds may still change before Friday's stable release. Production systems should normally stay on the **Stable** channel.

---

## Option 1: Built-in Nightly (`next`) Channel (Portal & CLI)

Starting with the release that introduces the **Release channel** selector (or immediately after upgrading to `next` via Option 2 below), switching channels is built directly into AiPBX:

### From the Web Portal

1. Open **System → System Update**.
2. Set **Release channel** to **Nightly (`next` branch)** and confirm.
3. Click **Check for Updates**, review the commit log under **What's new**, and click **Update**.
   - A full backup (`aipbx-YYYYmmdd-HHMM-before-update`) is created automatically before every update, and automatic rollback applies if any step fails.
4. *(Optional — Automatic Nightly Updates)* Open **System → System Update → Scheduled Automatic Updates**, choose **Daily**, select **AiPBX core releases** and **Installed community catalog plugins**, and click **Save**.
5. *(Community Plugins)* When the **Nightly (`next`)** channel is active and **Community catalog** is enabled under **System → Plugins**, AiPBX automatically checks and installs from the Ed25519-signed [`catalog-next`](https://github.com/mahirgul/AiPBX-plugins/releases/tag/catalog-next) prerelease feed instead of the stable `catalog` feed.

### From the CLI

```bash
# Persist the Nightly (next) channel for future manual & scheduled updates
sudo /usr/local/sbin/aipbx-system-state update-channel next

# Check and apply the latest nightly commit
sudo aipbx-update --check
sudo aipbx-update

# Or run a one-off check/update against next without changing the saved channel
sudo aipbx-update --channel next --check
sudo aipbx-update --channel next
```

---

## Option 2: Testing `next` Today from `v1.86.0` (Before Friday)

If your server is currently running `v1.86.0` (which does not yet have the **Release channel** selector in the UI), follow these steps to test `next` today:

### 1. Take a full backup first

```bash
sudo /usr/local/sbin/aipbx-backup --label before-next
```

### 2. Upgrade AiPBX core to `next`

> [!NOTE]
> A manual `git checkout -B next origin/next` skips the release-signer verification (`/etc/aipbx-release-signers`) that `aipbx-update` performs automatically. Once you are on `next`, prefer `aipbx-update` (or the portal **System → System Update** page) for subsequent updates.

```bash
sudo git -c safe.directory=/opt/aipbx -C /opt/aipbx fetch --tags --force --prune origin
sudo git -c safe.directory=/opt/aipbx -C /opt/aipbx checkout -B next origin/next
sudo bash /opt/aipbx/install.sh --upgrade
```

`install.sh --upgrade` preserves all existing credentials, database data, certificates, and Asterisk settings while applying new migrations and rebuilding services.

Once this finishes, your server also has the built-in **Release channel** selector in **System → System Update**.

### 3. Update community plugins (WhatsApp, Telegram, Messenger, SMS, Auto Dialer, etc.)

You can update plugins in either of two ways (all existing plugin settings and chat/campaign data are preserved):

- **Automatic via Nightly Catalog:** In **System → System Update**, set **Release channel** to **Nightly (`next` branch)**. Then open **System → Plugins → Catalog** (make sure the community catalog is turned on) and click **Update** next to `whatsapp`, `telegram`, or any other updated plugin (or click **Update all**).
- **Direct ZIP upload:** Download pre-built `.zip` archives directly from the [`catalog-next` prerelease](https://github.com/mahirgul/AiPBX-plugins/releases/tag/catalog-next) (for example `whatsapp.zip` and `telegram.zip`), compare each archive's `sha256sum` against the Ed25519-signed `catalog.json` (the catalog is signed and binds each `.zip` by its SHA-256 hash), and then upload it under **System → Plugins → Upload `.zip`**.

### 4. Verify health

```bash
sudo aipbx-selftest
```

---

## Returning to the Stable Channel

### Recommended (wait for Friday's release — zero data loss)

1. Open **System → System Update** and switch **Release channel** back to **Stable (official releases)** (or run `sudo /usr/local/sbin/aipbx-system-state update-channel stable`).
2. Your server stays safely on its current build until the next tagged official release (`vX.Y.Z`) is published on Friday, then updates cleanly back onto Stable.

### Immediate rollback before Friday

Do **not** manually check out an older git tag over a `next` database — schema migrations introduced on `next` cannot be reversed by a code downgrade alone. Instead, restore the backup taken before switching:

```bash
# List available backups
ls -lt /var/backups/aipbx-daily/

# Restore the pre-next snapshot
sudo aipbx-restore aipbx-YYYYmmdd-HHMM-before-next
```

You can also restore the backup directly from **System → Backup & Restore** in the web portal.

---

## See Also

- [Backups, Recovery & Rollback](backup-and-rollback.md)
- [CLI & Server Commands](cli.md)
- [Release & Stabilization Checklist](RELEASE_CHECKLIST.md)
