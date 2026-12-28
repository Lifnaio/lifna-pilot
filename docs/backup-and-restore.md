# Backing up and restoring

For people who run their own Pilot, installed as in [Installing and updating a self-hosted Pilot](self-hosting.md). The commands use that guide's paths and names.

## What to back up

A full backup is these three things, taken together:

| What | Where | Without it |
| --- | --- | --- |
| The database | MySQL, database `pilot` | Everything is lost: accounts, teams, tasks, conversations, plans and the audit trail |
| `.env`, above all `APP_KEY` | `/var/www/pilot/.env` | The database comes back, but nothing encrypted in it can be read (see [below](#if-app_key-is-lost)) |
| Stored files | `storage/app/private`, or your bucket if `PILOT_CHAT_IMAGES_DISK` names one | Screenshots, attached files and saved designs in task chats are missing. The conversations stay |

`.env` also holds the GitHub App's private key, the client secrets and your mail password. All of those can be made again. `APP_KEY` can't.

You don't need the code, `vendor/`, `node_modules/`, `public/build` or the rest of `storage/`: they come from the repository or are made again. Note which version you run, because a backup is restored to that same version. Your repositories, pull requests and tickets live in GitHub, GitLab and Jira, not in Pilot.

**Keep `APP_KEY` apart from the database backups**, for example in a password manager. Anyone with both can read every token your teams have stored. For the same reason, encrypt the backups and keep them off the server.

## Make a backup

As root, create `/root/pilot-db.cnf` with the database password from the installation, and run `chmod 600 /root/pilot-db.cnf`:

```ini
[client]
user = pilot
password = "a-long-random-password"
```

Save this as `/usr/local/sbin/pilot-backup` and run `chmod 700 /usr/local/sbin/pilot-backup`:

```bash
#!/bin/bash
set -euo pipefail
umask 077

to=/var/backups/pilot/$(date +%Y-%m-%d-%H%M%S)
mkdir -p "$to"

mysqldump --defaults-extra-file=/root/pilot-db.cnf --single-transaction --no-tablespaces pilot | gzip > "$to/database.sql.gz"
tar -czf "$to/files.tar.gz" -C /var/www/pilot/storage/app private
cp /var/www/pilot/.env "$to/env"
git -c safe.directory=/var/www/pilot -C /var/www/pilot rev-parse HEAD > "$to/version"

find /var/backups/pilot -mindepth 1 -maxdepth 1 -type d -mtime +14 -exec rm -rf {} +
echo "$to"
```

It can run while people are working: `--single-transaction` takes the database as it was at one moment. The database goes first, so a screenshot added during the backup is at worst an extra file.

Run it once by hand, then every night with `sudo crontab -e`:

```cron
30 2 * * * /usr/local/sbin/pilot-backup > /dev/null
```

It keeps 14 days on the server. Copy `/var/backups/pilot` somewhere else too, encrypted, or a lost server takes the backups with it. The `env` file in each backup contains `APP_KEY`: if the copies go where the database shouldn't be readable, leave that file out and keep the key separately.

If screenshots are in an S3-compatible bucket, the `files` archive doesn't have them. Turn on versioning or replication for the bucket instead.

## Restore

These steps work on a new server or over a broken installation. Everything done since the backup is lost.

1. **Install the same version.** On a new server, follow steps 1 to 3 of the [installation guide](self-hosting.md), then check out the commit in the backup's `version` file: `git checkout <commit>`. On an existing one, stop it first with `php artisan down`.

   Don't add the scheduler yet. A restored copy running beside the original would act on the same tickets and pull requests, and email the same people.

2. **Put back `.env`**, as root, from the directory of the backup you want:

   ```bash
   cd /var/backups/pilot/2027-01-31-023000
   install -o pilot -g pilot -m 600 env /var/www/pilot/.env
   ```

   Change `DB_PASSWORD` if the new database has another password, and `APP_URL` if the address changed. **Don't run `key:generate`**: the key has to be the one from the backup.

3. **Load the database into an empty one.** This deletes what is in it now:

   ```bash
   mysql -e 'DROP DATABASE IF EXISTS pilot; CREATE DATABASE pilot CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;'
   gunzip -c database.sql.gz | mysql pilot
   ```

4. **Put back the files**:

   ```bash
   tar -xzf files.tar.gz -C /var/www/pilot/storage/app
   chown -R pilot:pilot /var/www/pilot/storage/app
   ```

5. **Build it**, as the `pilot` user, with the commands in step 5 of the installation guide, leaving out `key:generate` and `pilot:create-user`. `migrate` should answer "Nothing to migrate". If it doesn't, the code is newer than the backup.

6. **Check the key fits**, still as `pilot` in `/var/www/pilot`:

   ```bash
   php artisan tinker --execute='
     $read = 0;
     foreach (["AiCredential" => "api_key", "HostingConnection" => "credential", "LogConnection" => "credential", "GitLabConnection" => "token", "JiraConnection" => "access_token", "FigmaConnection" => "access_token"] as $model => $field) {
         foreach (("App\\Models\\".$model)::all() as $row) { $row->$field; $read++; }
     }
     echo "$read stored credentials can be read";'
   ```

   "The payload is invalid" or "The MAC is invalid" means `APP_KEY` isn't the one these were stored with. Correct it in `.env`, run `php artisan config:cache` and try again. Don't carry on with the wrong key: new credentials would be stored with it, and you would have two sets.

7. **Finish**: on a new server, do step 6 of the installation guide. On an existing one, restart PHP and run `php artisan up`. Sign in, open a task with a screenshot, and only then add the scheduler, once the original is switched off.

If the address changed, update it in the GitHub App, and in the Atlassian and Figma apps if you use them.

### Practise it

A backup nobody has restored is a guess. Restore one to a spare machine now and then, with the scheduler off and `MAIL_MAILER=log` in its `.env`, so it does nothing to the outside world by itself. Delete it afterwards: it holds real credentials.

## If `APP_KEY` is lost

Accounts, passwords, teams, tasks and the audit trail don't depend on it and still work. These are encrypted with it and can't be recovered by anyone:

- AI provider keys, and hosting and log service tokens
- GitLab, Jira and Figma connections
- two-factor authentication secrets and recovery codes, so people who use it can't sign in
- push notification devices

Everyone is also signed out. To start again with a new key, first make a backup. Then run `php artisan key:generate --force` and `php artisan config:cache` as `pilot`, and clear what can no longer be read with `sudo mysql pilot`:

```sql
DELETE FROM ai_credentials;
DELETE FROM hosting_connections;
DELETE FROM log_connections;
DELETE FROM gitlab_connections;
DELETE FROM jira_connections;
DELETE FROM figma_connections;
DELETE FROM push_devices;
DELETE FROM jira_app_installations;
UPDATE users SET two_factor_secret = NULL, two_factor_recovery_codes = NULL, two_factor_confirmed_at = NULL;
```

This turns two-factor authentication off for everyone, so ask people to set it up again. Teams then add their keys and connections again. GitHub connections aren't affected, because Pilot stores no GitHub token.

## Changing `APP_KEY`

If the key has leaked, you can replace it without losing anything. Move the old one to `APP_PREVIOUS_KEYS` in `.env`, set a new `APP_KEY` and run `php artisan config:cache`. Pilot then reads what was stored with the old key and writes with the new one. Keep `APP_PREVIOUS_KEYS`, and back it up like the key, for as long as anything stored before the change is still in use. Whoever has the old key and an old backup can still read what is in it, so ask teams to replace their tokens too.
