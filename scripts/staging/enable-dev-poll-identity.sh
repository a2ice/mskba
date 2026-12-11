#!/usr/bin/env bash
# Owner-authorized flag activation on the approved DEV bot only.
# Invoked after exact green deployment, sharing DEV deployment concurrency.
set -euo pipefail
umask 077
test "$#" -eq 1
expected_sha="$1"
[[ "$expected_sha" =~ ^[0-9a-f]{40}$ ]]
test "$(id -un)" = deploy
cd /var/www/mskba-dev-next
test "$(git rev-parse HEAD)" = "$expected_sha"
git fetch origin dev --quiet
test "$(git rev-parse origin/dev)" = "$expected_sha"
git diff --quiet HEAD -- . ':(exclude)public/build/**'
test -f .dev-bootstrap-complete
test "$(stat -c '%U:%G:%a' .env)" = 'deploy:www-data:640'
grep -Fxq 'APP_ENV=staging' .env
grep -Fxq 'APP_URL=https://dev.mskba.ru' .env
grep -Fxq 'TELEGRAM_UPDATES_TRANSPORT=webhook' .env
python3 scripts/check-dev-telegram-transport.py .env "$HOME/.config/mskba-dev"
d() { docker compose --env-file .env -f compose.dev.yaml -f compose.dev.local.yaml --profile telegram-dev "$@"; }
d config --quiet
running=$(d ps --status running --services)
grep -Fxq telegram-dev-queue <<< "$running"
grep -Fxq phpfpm <<< "$running"
php_check() {
  d exec -T -e MSKBA_EXPECT_FEATURE="$1" phpfpm php <<'PHP'
<?php
try {
    require "vendor/autoload.php";
    $app = require "bootstrap/app.php";
    $app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    $ok = config("app.env") === "staging"
        && config("app.url") === "https://dev.mskba.ru"
        && config("telegram.updates_transport") === "webhook"
        && (string) config("telegram.staging.bot_id") === "9110836906"
        && \App\Modules\Telegram\Infrastructure\Services\TelegramStagingGuard::hasPinnedIdentity()
        && \App\Modules\Telegram\Infrastructure\Services\TelegramStagingGuard::allowsUpdate(["message" => ["chat" => ["id" => -5377890348]]])
        && config("telegram.queue_connection") === "telegram_dev"
        && \Illuminate\Support\Facades\Schema::hasTable("telegram_poll_identity_provisions")
        && config("features.telegram.poll_provisional_identity") === (getenv("MSKBA_EXPECT_FEATURE") === "true");
    if (!$ok) { echo "DEV_POLL_IDENTITY_RUNTIME_CHECK_FAILED\n"; exit(1); }
    $chat = \App\Modules\Telegram\Domain\Models\TelegramChat::query()->where("telegram_chat_id", -5377890348)->first();
    if (!$chat || !$chat->is_active || !$chat->publishes_events || $chat->publishes_coordination) {
        echo "DEV_POLL_IDENTITY_GROUP_CHECK_FAILED\n"; exit(1);
    }
    echo "DEV_POLL_IDENTITY_RUNTIME_OK\n";
} catch (\Throwable $e) { echo "DEV_POLL_IDENTITY_CHECK_EXCEPTION\n"; exit(1); }
PHP
}
php_check false
baseline=$(curl --silent --show-error --output /dev/null --write-out '%{http_code}' --max-time 10 -H 'Host: dev.mskba.ru' http://127.0.0.1:8001/) || baseline=000
echo "DEV_HTTP_HOME_BASELINE $baseline"
case "$baseline" in 2??|3??) ;; *) echo DEV_HTTP_BASELINE_FAILED; exit 1 ;; esac
backup=$(mktemp "$HOME/.config/mskba-dev/poll-identity-env.XXXXXXXX")
chmod 600 "$backup"
cat .env >"$backup"
had_cache=0
test ! -f bootstrap/cache/config.php || had_cache=1
refresh_cache() {
  d exec -T phpfpm php artisan config:clear >/dev/null || return 1
  if [ "$had_cache" -eq 1 ]; then d exec -T phpfpm php artisan config:cache >/dev/null || return 1; fi
}
restart_services() {
  d restart -t 95 phpfpm queue venue-schedule-queue >/dev/null || return 1
  # Nginx can retain a stale PHP-FPM upstream after an app restart.
  d restart nginx >/dev/null || return 1
  d up -d --no-build --no-deps telegram-dev-queue >/dev/null || return 1
}
finish() {
  status=$?
  trap - EXIT
  if [ "$status" -ne 0 ]; then
    echo DEV_POLL_IDENTITY_ACTIVATION_FAILED_RESTORING_FLAG
    if d stop -t 95 telegram-dev-queue >/dev/null 2>&1 &&
       cat "$backup" > .env && refresh_cache && restart_services && php_check false; then
      echo DEV_POLL_IDENTITY_FLAG_RESTORED
      rm -f "$backup"
    else
      echo DEV_POLL_IDENTITY_ROLLBACK_REVIEW_BACKUP_RETAINED
    fi
  else
    rm -f "$backup"
  fi
  exit "$status"
}
trap finish EXIT
d stop -t 95 telegram-dev-queue >/dev/null
python3 - <<'PY'
import os
from pathlib import Path
p=Path(".env")
key="FEATURE_TELEGRAM_POLL_PROVISIONAL_IDENTITY"
with p.open("r+",encoding="utf-8") as f:
    lines=f.read().splitlines()
    matches=[i for i,line in enumerate(lines) if line.startswith(key+"=")]
    assert len(matches)<=1
    if matches:
        assert lines[matches[0]] in (key+"=false",key+"=0")
        lines[matches[0]]=key+"=true"
    else:
        lines.append(key+"=true")
    f.seek(0)
    f.write("\n".join(lines)+"\n")
    f.truncate()
    f.flush()
    os.fsync(f.fileno())
PY
test "$(stat -c '%U:%G:%a' .env)" = 'deploy:www-data:640'
python3 scripts/check-dev-telegram-transport.py .env "$HOME/.config/mskba-dev"
refresh_cache
restart_services
running=$(d ps --status running --services)
grep -Fxq telegram-dev-queue <<< "$running"
php_check true
# Use the same homepage smoke check as the successful DEV deployment.
for attempt in $(seq 1 15); do
    status=$(curl --silent --show-error --output /dev/null --write-out '%{http_code}' --max-time 10 -H 'Host: dev.mskba.ru' http://127.0.0.1:8001/) || status=000
    echo "DEV_HTTP_HOME_STATUS $status (attempt $attempt)"
    case "$status" in
      2??|3??) echo DEV_HTTP_HEALTH_OK; break ;;
    esac
    test "$attempt" -lt 15
    sleep 3
done
echo DEV_POLL_PROVISIONAL_IDENTITY_ENABLED
