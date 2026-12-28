# Installing and updating a self-hosted Pilot

This guide puts Pilot on your own Linux server with nginx, PHP-FPM and MySQL. It needs no Lifna account and no other Lifna product. For local development, see the [README](../README.md); for Laravel Cloud, see [Deploying to Laravel Cloud](deploy-laravel-cloud.md).

The commands are for Ubuntu 24.04. On another system, use its package names and paths. Replace `pilot.example.com` with your address throughout.

## What you need

- A server with 2 GB of memory or more, and a domain name that points to it.
- PHP 8.3 or later, Composer 2, Node 20.19+ or 22.12+ (only to build the interface) and MySQL 8.
- An SMTP account, so Pilot can send confirmations, invitations and password resets.
- A certificate. Pilot must be served over HTTPS: in production its sign-in cookie is HTTPS-only.
- An Anthropic API key for each team, which its owner adds inside Pilot.

Pilot also needs to reach these over HTTPS: `api.anthropic.com`, `github.com` and `api.github.com`, plus whatever else you connect (Jira, GitLab, Figma, hosting, logs). Building the interface downloads fonts from `fonts.bunny.net` once and bundles them, so browsers never ask for them there.

## 1. Install the packages

```bash
sudo apt update
sudo apt install -y nginx mysql-server git unzip cron \
  php8.3-cli php8.3-fpm php8.3-mysql php8.3-curl php8.3-mbstring php8.3-xml php8.3-zip php8.3-gd php8.3-bcmath php8.3-intl
```

Ubuntu's own Composer and Node packages are too old. Install [Composer](https://getcomposer.org/download/) as `/usr/local/bin/composer`, and Node 22 from [nodejs.org](https://nodejs.org/en/download) or [NodeSource](https://github.com/nodesource/distributions).

## 2. Create the database

Run `sudo mysql`, then, with a password of your own:

```sql
CREATE DATABASE pilot CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'pilot'@'localhost' IDENTIFIED BY 'a-long-random-password';
GRANT ALL PRIVILEGES ON pilot.* TO 'pilot'@'localhost';
```

## 3. Download Pilot

Pilot runs as its own user, which owns the files.

```bash
sudo useradd --system --create-home --shell /bin/bash pilot
sudo mkdir -p /var/www/pilot
sudo chown pilot:pilot /var/www/pilot
sudo -iu pilot
```

The rest of this section and the next two are run as that `pilot` user.

```bash
git clone https://github.com/Lifnaio/lifna-pilot.git /var/www/pilot
cd /var/www/pilot
git tag --list 'v*' --sort=-version:refname | head -1
```

If that prints a version, switch to it, for example `git checkout v1.2.0`. If it prints nothing, there is no release yet: stay on `main`, and note the commit (`git rev-parse --short HEAD`) so you can come back to it.

## 4. Configure it

```bash
cp .env.example .env
chmod 600 .env
```

Change these in `.env`. A line that starts with `#` needs the `#` removed.

| Variable | Value |
| --- | --- |
| `APP_ENV` | `production` |
| `APP_DEBUG` | `false` |
| `APP_URL` | `https://pilot.example.com`. Links in emails are built from it |
| `LOG_STACK`, `LOG_LEVEL` | `daily` and `warning`, so the log is split by day and doesn't fill the disk |
| `DB_CONNECTION` | `mysql` |
| `DB_HOST`, `DB_PORT` | `127.0.0.1` and `3306` |
| `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` | `pilot`, `pilot` and the password from step 2 |
| `PILOT_REGISTRATION` | `false`, unless anyone may sign up. Invited people can always join |
| `MAIL_MAILER` | `smtp` |
| `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD` | From your email provider |
| `MAIL_SCHEME` | `smtps` for port 465. Leave it as `null` for port 587 |
| `MAIL_FROM_ADDRESS` | An address your provider lets you send from |
| `PILOT_OPERATOR_NAME`, `PILOT_PRIVACY_EMAIL` | Who runs this installation, shown on the privacy page |

Leave `SESSION_DOMAIN` and `SESSION_ENCRYPT` as they are. Sessions, cache and locks use the database, which is enough for one server. Everything else is optional and explained in `.env.example`.

## 5. Build it

```bash
composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader
npm ci --include=dev
npm run build
php artisan key:generate
php artisan migrate --force
php artisan config:cache
php artisan route:cache
php artisan view:cache
```

`key:generate` writes `APP_KEY` to `.env`. It encrypts every token and key Pilot stores, so **copy it somewhere safe now**, away from the server, and never change it. Without it a backup can't be fully restored: see [Backing up and restoring](backup-and-restore.md).

The settings are cached. After any later change to `.env`, run `php artisan config:cache` again.

Create your account. It asks for a password:

```bash
php artisan pilot:create-user you@example.com --name="Your Name"
```

Then type `exit` to go back to your own user.

## 6. Run it with PHP-FPM and nginx

Create `/etc/php/8.3/fpm/pool.d/pilot.conf`:

```ini
[pilot]
user = pilot
group = pilot
listen = /run/php/pilot.sock
listen.owner = www-data
listen.group = www-data
pm = dynamic
pm.max_children = 20
pm.start_servers = 4
pm.min_spare_servers = 2
pm.max_spare_servers = 6
request_terminate_timeout = 0
php_admin_value[memory_limit] = 512M
php_admin_value[upload_max_filesize] = 6M
php_admin_value[post_max_size] = 25M
```

Pilot answers in the chat and writes changes **after** the page has been sent, in the same PHP process, for up to several minutes. That is why it needs no queue worker, and why two of these lines matter:

- `pm.max_children` is how many things can happen at once, replies included. Raise it if pages wait while several tasks are running, and allow for the memory.
- `request_terminate_timeout` must stay `0`, or replies are cut off part way.

Create `/etc/nginx/sites-available/pilot`:

```nginx
server {
    listen 80;
    server_name pilot.example.com;
    return 301 https://$host$request_uri;
}

server {
    listen 443 ssl http2;
    server_name pilot.example.com;
    root /var/www/pilot/public;
    index index.php;

    ssl_certificate     /etc/letsencrypt/live/pilot.example.com/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/pilot.example.com/privkey.pem;

    client_max_body_size 25m;

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    location = /index.php {
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;
        fastcgi_pass unix:/run/php/pilot.sock;
        fastcgi_read_timeout 120s;
    }

    location ~ /\. {
        deny all;
    }
}
```

Only `public/` may be served. Pointing nginx at the folder above it would publish `.env`.

Get the certificate, then turn the site on. With Let's Encrypt:

```bash
sudo apt install -y certbot
sudo certbot certonly --standalone -d pilot.example.com \
  --pre-hook "systemctl stop nginx" --post-hook "systemctl start nginx"
sudo ln -s /etc/nginx/sites-available/pilot /etc/nginx/sites-enabled/pilot
sudo nginx -t
sudo systemctl restart php8.3-fpm nginx
```

Certbot renews it by itself, using the same hooks.

**Behind a load balancer or another proxy?** Pilot doesn't read `X-Forwarded-*` headers, so tell nginx instead. If the proxy handles HTTPS and speaks plain HTTP to this server, drop the redirect, listen on port 80 and add `fastcgi_param HTTPS on;` after the `include` line. For people's real addresses, which the sign-in limits count, use nginx's `set_real_ip_from` (the proxy's address only) and `real_ip_header`.

## 7. Turn on the scheduler

Run `sudo crontab -u pilot -e` and add:

```cron
* * * * * cd /var/www/pilot && php artisan schedule:run >> /dev/null 2>&1
```

Without it Pilot still works when someone opens a task, but nothing happens on its own: no Jira pickup, overnight plans, conflict checks, security scans or reminder emails.

## 8. Check it

```bash
curl -I https://pilot.example.com/up
sudo -u pilot bash -c 'cd /var/www/pilot && php artisan schedule:list'
```

The first should say `200`. Then sign in and:

1. Under **Settings → Members** in a team, invite another address of yours. The email should arrive with a link that starts with your `APP_URL`. If it doesn't, look in `storage/logs/`.
2. Add an Anthropic API key under **Settings → AI providers**.

If you want the super admin area, which covers every team on the installation, turn on two-factor authentication for your account and run `php artisan pilot:super-admin you@example.com` as the `pilot` user.

## 9. Connect GitHub and the rest

Pilot works on repositories through a GitHub App that you register yourself. Follow [Registering the GitHub App](github-app.md), with your `APP_URL`. GitHub has to reach `https://pilot.example.com/github/webhook` from the internet to report reviews, checks and merges. Without that, Pilot still catches up when someone opens the task.

Each of these is optional: [GitLab](gitlab.md), [Jira](jira.md), [Figma](figma.md), [Upsun](upsun.md), [Vallic Cloud](vallic.md), [error logs](logs.md) and [push notifications](notifications.md).

After adding their variables to `.env`, run `php artisan config:cache`.

## Updating

Read what changed first: the [releases](https://github.com/Lifnaio/lifna-pilot/releases) say what is new, and the comparison below shows new settings. As the `pilot` user:

```bash
cd /var/www/pilot
git fetch --tags origin
git diff HEAD v1.3.0 -- .env.example
```

Use the version you are moving to in place of `v1.3.0`. Without releases, use `origin/main`.

1. **Stop new work and let running work finish.** Pilot shows a maintenance page while it is down.

   ```bash
   php artisan down
   php artisan tinker --execute='echo App\Models\TaskMessage::where("status", "pending")->count();'
   ```

   That number is how many replies and changes are being written. Repeat the second command until it is `0`, since a restart cuts them off. One that stays above `0` for more than 15 minutes was already cut off earlier and can be ignored.

2. **Back up** the database, `.env` and stored files, as in [Backing up and restoring](backup-and-restore.md). A database migration can't always be undone, so this is your way back.

3. **Install the new version**, adding any new settings you want to `.env` first.

   ```bash
   git checkout v1.3.0
   composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader
   npm ci --include=dev
   npm run build
   php artisan migrate --force
   php artisan config:cache
   php artisan route:cache
   php artisan view:cache
   ```

   On `main`, use `git merge --ff-only origin/main` instead of the `git checkout`.

4. **Restart PHP** from your own user, so no process keeps the old code: `sudo systemctl restart php8.3-fpm`.

5. **Come back up**, as the `pilot` user: `php artisan up`. Open Pilot and check `/up` again.

### Going back

If the update went wrong, put back both the code and the database, because the old code may not understand the new tables: `php artisan down`, `git checkout` the version you had, repeat the `composer`, `npm` and `cache` commands but **not** `migrate`, restore the database from step 2, restart PHP and run `php artisan up`. Anything people did since the backup is lost.

## When something is wrong

| What you see | What to check |
| --- | --- |
| "500 Server Error" on every page | `storage/logs/`. Often `npm run build` wasn't run (`ViteManifestNotFoundException`), or `storage/` and `bootstrap/cache/` aren't owned by `pilot` |
| "502 Bad Gateway" | PHP-FPM isn't running, or the socket's name differs between the pool and nginx |
| Signing in returns to the sign-in page, or says "Page expired" | The site is open over `http://`, or a proxy handles HTTPS and `fastcgi_param HTTPS on;` is missing |
| Links in emails go to the wrong address | `APP_URL`, then `php artisan config:cache` |
| A setting in `.env` has no effect | `php artisan config:cache` |
| Replies stop part way | `request_terminate_timeout`, and whether PHP was restarted meanwhile |
| Nothing happens overnight | The crontab line, and `php artisan schedule:list` |
