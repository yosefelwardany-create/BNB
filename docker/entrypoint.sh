#!/bin/sh
#
# Container entrypoint.
#
# Prepares the application, then hands over to whatever command the container
# was started with (the web server, a queue worker, or the scheduler).

set -e

echo "[habitat] starting as: $*"

# Render injects PORT; Caddy binds to SERVER_NAME.
if [ -n "$PORT" ]; then
    export SERVER_NAME=":$PORT"
fi

# Fail fast and loudly on a missing key rather than booting an application
# that cannot decrypt the data it is about to read.
if [ -z "$APP_KEY" ]; then
    echo "[habitat] APP_KEY is not set." >&2
    echo "[habitat] Generate one with 'php artisan key:generate --show' and set it in the service's environment." >&2
    exit 1
fi

# Wait for the database. A fresh Render deploy can start the service before
# the managed database finishes provisioning.
if [ -n "$DB_URL" ] || [ -n "$DB_HOST" ]; then
    echo "[habitat] waiting for the database..."
    attempt=0
    until php artisan db:show --quiet >/dev/null 2>&1; do
        attempt=$((attempt + 1))
        if [ "$attempt" -ge 30 ]; then
            echo "[habitat] the database did not become reachable in time." >&2
            exit 1
        fi
        sleep 2
    done
    echo "[habitat] database is reachable."
fi

# Only one role migrates, so a deploy cannot run migrations concurrently from
# the web service, the worker and the cron job.
if [ "$RUN_MIGRATIONS" = "true" ]; then
    echo "[habitat] running migrations..."
    php artisan migrate --force --isolated

    echo "[habitat] synchronising reference data..."
    php artisan permissions:sync
    php artisan amenities:sync

    # A property with no listing cannot be booked, put on a calendar or priced,
    # because all three take a listing. Properties created before that became
    # automatic are in that state and there is no way to run a command against a
    # deployed instance, so the repair runs here. Additive and idempotent: it
    # creates what is missing, edits nothing, and once none are left it says so.
    php artisan properties:ensure-listings

    # Every client account holds an account-holder owner record, a management
    # agreement and an ownership row per property. Additive and idempotent, like
    # the listing repair above: it creates what is missing and overwrites
    # nothing. Membership conversion is a separate, explicit step
    # (clients:provision --reconcile-memberships) that is never run on boot.
    php artisan clients:provision

    # A platform owner from the service's settings, for an operator with no
    # shell: PLATFORM_ADMIN_EMAIL and a temporary PLATFORM_ADMIN_PASSWORD.
    # Creates the account once; an account that exists keeps its password.
    if [ -n "$PLATFORM_ADMIN_EMAIL" ]; then
        php artisan platform:create-admin \
            || echo "[habitat] the platform owner from PLATFORM_ADMIN_EMAIL was not created." >&2
    fi

    # Bookings confirmed on the channel but still shown as an inquiry: closed
    # here from what is stored, with the conversation moved onto the booking,
    # then every connection's open inquiries are re-read from the queue.
    # Idempotent; a failure never stops the deploy.
    php artisan reservations:sync-statuses --queue \
        || echo "[habitat] the reservation status repair did not finish; the hourly run will retry." >&2

    # A sample client account (Juan Lopez, five properties in Bogotá) for the
    # live platform: no login, no channel connection, nothing sent to anyone.
    # Runs once; with the account already there it changes nothing. The sync
    # queue keeps its follow-up work inside its own transaction.
    if [ "$SEED_JUAN_LOPEZ_SAMPLE" = "true" ]; then
        echo "[habitat] creating the Juan Lopez sample account..."
        QUEUE_CONNECTION=sync php artisan db:seed --class=JuanLopezDemoSeeder --force \
            || echo "[habitat] the Juan Lopez sample account could not be created; nothing was kept." >&2
    fi

    if [ "$SEED_DEMO_DATA" = "true" ]; then
        echo "[habitat] seeding demonstration data..."
        php artisan db:seed --class=DemoSeeder --force
    fi
fi

# Caches are rebuilt on every boot because the filesystem is immutable and the
# environment can differ between deploys.
# `optimize` caches the configuration, routes, events and compiled views.
php artisan optimize

# Public storage symlink for locally stored uploads.
php artisan storage:link --force >/dev/null 2>&1 || true

# Both background builds run at the lowest CPU priority: they share the web
# container with live requests and must never be what slows those down.
#
# The Bogota Colombia sample account (ten properties), and then the Demo
# Hospitality Group account it replaces: that one's logins share a published
# password. Built in the background once the server is about to start: over a
# distant database it takes longer than the platform waits for a port, and a
# deploy must never wait on sample data. It is one transaction, so a restart
# part-way keeps nothing and the next boot starts again. The settings cache is
# bypassed so the sync queue applies and its follow-up work (turnover cleans)
# stays inside that transaction. The demo account is kept while SEED_DEMO_DATA
# is true, since the demo seeder would rebuild it.
if [ "$RUN_MIGRATIONS" = "true" ] && [ "$SEED_BOGOTA_SAMPLE" = "true" ]; then
    (
        export APP_CONFIG_CACHE=/tmp/habitat-sample-config.php QUEUE_CONNECTION=sync
        echo "[habitat] creating the Bogota Colombia sample account in the background..."
        if nice -n 19 php artisan db:seed --class=BogotaColombiaSampleSeeder --force; then
            if [ "$SEED_DEMO_DATA" = "true" ]; then
                echo "[habitat] Demo Hospitality Group kept: SEED_DEMO_DATA is true." >&2
            else
                php artisan db:seed --class=RetireDemoHospitalitySeeder --force \
                    || echo "[habitat] Demo Hospitality Group could not be removed; nothing was changed." >&2
            fi
        else
            echo "[habitat] the Bogota Colombia sample account could not be created; nothing was kept." >&2
        fi
    ) &
fi

# Stays Hospitality (Cairo): their properties and photos from their booking
# site, with sample bookings, payments, messages, cleans and statements. No
# login, no channel connection, nothing sent. Built in the background like the
# Bogota sample, in one transaction; once the account exists it only adds
# photos a property is missing.
if [ "$RUN_MIGRATIONS" = "true" ] && [ "$SEED_STAYS_HOSPITALITY" = "true" ]; then
    (
        export APP_CONFIG_CACHE=/tmp/habitat-stays-config.php QUEUE_CONNECTION=sync
        echo "[habitat] creating the Stays Hospitality account in the background..."
        nice -n 19 php artisan db:seed --class=StaysHospitalitySeeder --force \
            || echo "[habitat] the Stays Hospitality account could not be created; nothing was kept." >&2
    ) &
fi

echo "[habitat] ready."

# A failed exec leaves no useful trace: the shell prints one line and the
# container exits 126, which looks identical whether the binary is missing, not
# executable, or refused by the platform. The most likely cause of the last is a
# file capability on a host that sets no_new_privs, so that is reported by name.
case "$1" in
    */*) target="$1" ;;
    *)   target=$(command -v "$1" 2>/dev/null || true) ;;
esac

if [ -z "$target" ] || [ ! -e "$target" ]; then
    echo "[habitat] cannot start: '$1' was not found." >&2
    exit 127
fi

if [ ! -x "$target" ]; then
    echo "[habitat] cannot start: '$target' is not executable." >&2
    exit 126
fi

if command -v getcap >/dev/null 2>&1; then
    caps=$(getcap "$target" 2>/dev/null || true)
    if [ -n "$caps" ]; then
        echo "[habitat] warning: $caps" >&2
        echo "[habitat] a binary carrying file capabilities cannot be executed on a host that sets no_new_privs; strip them at build time with 'setcap -r'." >&2
    fi
fi

exec "$@"
