#!/bin/sh
# Started by playwright.config.js, which sets the environment. Seeds a fresh demo each run.
set -e
rm -f "$DB_DATABASE"
mkdir -p "$(dirname "$DB_DATABASE")"
touch "$DB_DATABASE"
php artisan migrate --force --quiet
php artisan lifna:demo:seed
# Not `artisan serve`: its server outlives it, and the tests would never finish.
cd public
# Its own chatter goes to a file; Laravel writes real errors to storage/logs.
exec php -q -S "127.0.0.1:$PILOT_BROWSER_PORT" ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php 2> "$DB_DATABASE.log"
