#!/usr/bin/env bash
# Explicitly invoked only after verified DEV deployment and owner authorization.
# Never enable shell tracing. Do not copy production credentials.
set -euo pipefail
umask 077
expected_sha="${1:-}"
[[ "$expected_sha" =~ ^[0-9a-f]{40}$ ]]
test "$(id -un)" = deploy
cd /var/www/mskba-dev-next
test "$(git rev-parse HEAD)" = "$expected_sha"
git fetch origin dev --quiet
test "$(git rev-parse origin/dev)" = "$expected_sha"
git diff --quiet HEAD -- . ':(exclude)public/build/**'
test -f .dev-bootstrap-complete
test -f scripts/check-dev-telegram-transport.py
test "$(stat -c '%U:%G:%a' .env)" = 'deploy:www-data:640'
grep -Fxq 'APP_ENV=staging' .env
grep -Fxq 'APP_URL=https://dev.mskba.ru' .env
grep -Fxq 'TELEGRAM_UPDATES_TRANSPORT=disabled' .env
python3 scripts/check-dev-telegram-transport.py .env "$HOME/.config/mskba-dev"
# The workflow invoking this script must share ci-refs/heads/dev concurrency.
available=$(awk '/^MemAvailable:/ {print int($2/1024)}' /proc/meminfo)
echo "DEV_RAM_AVAILABLE_MIB $available"
test "$available" -ge 400 || { echo 'DEV_ACTIVATION_REFUSED_LOW_RAM'; exit 1; }
d() { docker compose --env-file .env -f compose.dev.yaml -f compose.dev.local.yaml "$@"; }
d config --quiet || { echo DEV_COMPOSE_CONFIG_FAILED; exit 1; }
# Capture the complete Compose output before matching. grep -q can close
# the pipe early and make Compose exit 255 under pipefail.
services=$(d --profile telegram-dev config --services) || { echo DEV_WORKER_DEFINITION_READ_FAILED; exit 1; }
grep -Fxq telegram-dev-queue <<< "$services" || { echo DEV_WORKER_DEFINITION_MISSING; exit 1; }
running=$(d --profile telegram-dev ps --status running --services) || { echo DEV_WORKER_STATE_READ_FAILED; exit 1; }
if grep -Fxq telegram-dev-queue <<< "$running"; then
  echo 'DEV_ACTIVATION_REFUSED_WORKER_ALREADY_RUNNING'; exit 1
fi
echo DEV_COMPOSE_PREFLIGHT_OK
# Read exactly the existing network pin, without booting the production PHP app.
# Never source .env or print its contents. DEV API identity is verified again
# with certificate validation before any webhook registration.
pin=$(cd /var/www/mskba && grep -Fxq 'APP_ENV=production' .env && grep -Fxq 'APP_URL=https://mskba.ru' .env && sed -n 's/^TELEGRAM_API_IP=//p' .env) || { echo DEV_NETWORK_PIN_READ_FAILED; exit 1; }
printf '%s' "$pin" | python3 -c 'import ipaddress,sys; p=ipaddress.ip_address(sys.stdin.read().strip()); assert p.version==4 and p.is_global' 2>/dev/null || { echo DEV_NETWORK_PIN_INVALID; exit 1; }
echo DEV_NETWORK_PIN_OK
private_dir="$HOME/.config/mskba-dev"
work=$(mktemp -d "$private_dir/activation.XXXXXXXX")
chmod 700 "$work"
backup="$work/env.before"
candidate="$work/env.candidate"
cp .env "$backup"
chmod 600 "$backup"
had_cache=0
test ! -f bootstrap/cache/config.php || had_cache=1
changed=0
webhook_attempted=0
group_may_exist=0
# All application/network diagnostics return only fixed status labels.
php_phase() {
  d exec -T -e MSKBA_ACTIVATION_PHASE="$1" phpfpm php <<'PHP'
<?php
try {
    require "vendor/autoload.php";
    $app = require "bootstrap/app.php";
    $app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    $phase = getenv("MSKBA_ACTIVATION_PHASE");
    $fail = static function (string $code): never { echo $code."\n"; exit(1); };
    if (config("app.env") !== "staging" || config("app.url") !== "https://dev.mskba.ru") $fail("DEV_WRONG_APP");
    $group = -5377890348;
    $chat = \App\Modules\Telegram\Domain\Models\TelegramChat::query();
    $client = app(\App\Modules\Telegram\Infrastructure\Services\TelegramBotApiClient::class);
    if ($phase === "preflight") {
        if (config("telegram.updates_transport") !== "disabled") $fail("DEV_NOT_DISABLED");
        // A failed previous activation deliberately leaves this exact group disabled.
        // Permit retry only for that inert, verified group; never reuse an active
        // or differently configured chat.
        $existing = $chat->where("telegram_chat_id", $group)->first();
        if ($existing !== null && ($existing->title !== "MSKBA DEV"
            || $existing->type !== "group" || $existing->is_active
            || $existing->publishes_events || $existing->publishes_coordination
            || $existing->coordinationPublications()->exists()
            || $existing->contentPublications()->exists()
            || $existing->venueRentalPublications()->exists())) $fail("DEV_GROUP_ALREADY_EXISTS_REVIEW");
        if (\App\Modules\Telegram\Domain\Models\TelegramEventPublication::query()->where("chat_id", (string)$group)->exists()) $fail("DEV_GROUP_HAS_EXISTING_PUBLICATIONS_REVIEW");
        foreach (["telegram-dev-inbound", "telegram-dev-background"] as $name) {
            if (\Illuminate\Support\Facades\Queue::connection("telegram_dev")->size($name) !== 0) $fail("DEV_FRESH_QUEUE_NOT_EMPTY");
        }
        echo "DEV_LOCAL_PREFLIGHT_OK\n"; exit(0);
    }
    if ($phase === "rollback-group") {
        $chat->where("telegram_chat_id", $group)->update(["is_active"=>false,"publishes_events"=>false,"publishes_coordination"=>false]);
        echo "DEV_GROUP_DISABLED\n"; exit(0);
    }
    $keys = ["telegram.bot_token","telegram.bot_username","telegram.bot_domain","telegram.main_chat_id","telegram.webhook_secret"];
    $raw = [];
    foreach ($keys as $key) $raw[$key] = config($key);
    app(\App\Modules\Portal\Application\Services\SocialIntegrationSettings::class)->apply();
    foreach ($raw as $key=>$value) if (config($key) !== $value) $fail("DEV_DB_OVERRIDE_CONFLICT");
    if (config("telegram.updates_transport") !== "webhook"
        || (string)config("telegram.staging.bot_id") !== "9110836906"
        || (int)config("telegram.main_chat_id") !== $group
        || config("telegram.queue_connection") !== "telegram_dev"
        || config("telegram.queues.inbound") !== "telegram-dev-inbound"
        || config("telegram.queues.background") !== "telegram-dev-background"
        || (int)config("queue.connections.telegram_dev.retry_after") <= 90
        || !$client->isConfigured()) $fail("DEV_RUNTIME_CONFIG_INVALID");
    if ($phase === "verify") {
        $me = $client->call("getMe", [], 8)["result"] ?? [];
        if ((int)($me["id"] ?? 0) !== 9110836906 || strtolower($me["username"] ?? "") !== "mskba_dev_bot") $fail("DEV_WRONG_BOT");
        $wh = $client->call("getWebhookInfo", [], 8)["result"] ?? [];
        if (!empty($wh["url"])) $fail("DEV_WEBHOOK_ALREADY_SET_REVIEW");
        $remote = $client->call("getChat", ["chat_id"=>$group], 8)["result"] ?? [];
        if ((int)($remote["id"] ?? 0) !== $group || ($remote["type"] ?? "") !== "group" || ($remote["title"] ?? "") !== "MSKBA DEV") $fail("DEV_WRONG_GROUP");
        $membership = $client->call("getChatMember", ["chat_id"=>$group,"user_id"=>9110836906], 8)["result"] ?? [];
        if (!in_array($membership["status"] ?? "", ["administrator","creator"], true)) $fail("DEV_BOT_NOT_ADMIN");
        foreach (explode(",",(string)config("telegram.staging.allowed_chat_ids")) as $id) {
            if ((int)$id <= 0) continue;
            $membership = $client->call("getChatMember", ["chat_id"=>$group,"user_id"=>(int)$id],8)["result"] ?? [];
            if (!in_array($membership["status"] ?? "", ["administrator","creator","member"], true)) $fail("DEV_TESTER_NOT_MEMBER");
        }
        echo "DEV_EFFECTIVE_CONFIG_AND_REMOTE_IDENTITY_OK\n"; exit(0);
    }
    if ($phase === "register") {
        $chat->updateOrCreate(["telegram_chat_id"=>$group], ["title"=>"MSKBA DEV","type"=>"group","is_active"=>true,"publishes_coordination"=>false,"publishes_events"=>true]);
        echo "DEV_TEST_GROUP_REGISTERED\n"; exit(0);
    }
    if ($phase === "webhook") {
        $status = \Illuminate\Support\Facades\Artisan::call("telegram:configure-updates", ["--url"=>"https://dev.mskba.ru/api/integrations/telegram/webhook"]);
        if ($status !== 0) $fail("DEV_WEBHOOK_CONFIGURE_FAILED");
        $wh = $client->call("getWebhookInfo", [], 8)["result"] ?? [];
        if (($wh["url"] ?? "") !== "https://dev.mskba.ru/api/integrations/telegram/webhook"
            || !in_array("poll_answer", $wh["allowed_updates"] ?? [], true)) $fail("DEV_WEBHOOK_VERIFICATION_FAILED");
        echo "DEV_WEBHOOK_VERIFIED\n"; exit(0);
    }
    $fail("DEV_UNKNOWN_PHASE");
} catch (\Throwable) {
    // Never print exception URLs, configuration, tokens, or webhook secrets.
    echo "DEV_APPLICATION_PROBE_FAILED\n"; exit(1);
}
PHP
}
rollback() {
  rc=$?
  trap - EXIT
  if [ "$rc" -ne 0 ] && [ "$changed" -eq 1 ]; then
    echo 'DEV_ACTIVATION_FAILED: restoring local disabled transport'
    d --profile telegram-dev stop telegram-dev-queue >/dev/null 2>&1 || true
    if [ "$group_may_exist" -eq 1 ]; then php_phase rollback-group || true; fi
    if cat "$backup" > .env; then
      d exec -T phpfpm php artisan config:clear >"$work/rollback.log" 2>&1 || true
      if [ "$had_cache" -eq 1 ]; then d exec -T phpfpm php artisan config:cache >>"$work/rollback.log" 2>&1 || true; fi
      d restart -t 95 phpfpm queue venue-schedule-queue >>"$work/rollback.log" 2>&1 || echo 'DEV_ROLLBACK_RESTART_REVIEW_REQUIRED'
      if grep -Fxq 'TELEGRAM_UPDATES_TRANSPORT=disabled' .env; then echo 'DEV_LOCAL_TRANSPORT_DISABLED'; fi
    else
      echo 'DEV_ENV_RESTORE_FAILED_REVIEW_REQUIRED'
    fi
    if [ "$webhook_attempted" -eq 1 ]; then echo 'DEV_REMOTE_WEBHOOK_MAY_BE_SET_REVIEW_REQUIRED'; fi
  fi
  rm -f "$candidate"
  # Preserve protected rollback copy and logs for review; do not print their contents.
  exit "$rc"
}
trap rollback EXIT
echo DEV_APPLICATION_PREFLIGHT_START
php_phase preflight
# Build the candidate without printing any secret. Approval/token files must
# be owned by deploy, regular and mode 0600; only approved group and tester IDs.
python3 - "$private_dir" "$candidate" "$pin" <<'PY'
import json, os, re, secrets, stat, sys
from pathlib import Path
try:
    private, candidate, pin = Path(sys.argv[1]), Path(sys.argv[2]), sys.argv[3]
    def protected(name):
        p = private / name
        s = p.lstat()
        assert stat.S_ISREG(s.st_mode) and stat.S_IMODE(s.st_mode) == 0o600 and s.st_uid == os.getuid()
        return p.read_text().strip()
    approval = json.loads(protected("telegram-approval.json"))
    assert approval["bot_id"] == "9110836906"
    ids = approval["allowed_chat_ids"]
    assert isinstance(ids, list) and len(ids) >= 2 and ids.count("-5377890348")==1
    assert all(isinstance(i,str) and re.fullmatch(r"[1-9][0-9]*",i) for i in ids if i!="-5377890348")
    token = protected("telegram-token")
    assert re.fullmatch(r"9110836906:[A-Za-z0-9_-]+",token)
    values = {
        "TELEGRAM_UPDATES_TRANSPORT":"webhook",
        "TELEGRAM_BOT_TOKEN":token,
        "TELEGRAM_BOT_USERNAME":"mskba_dev_bot",
        "TELEGRAM_BOT_DOMAIN":"dev.mskba.ru",
        "TELEGRAM_MAIN_CHAT_ID":"-5377890348",
        "TELEGRAM_DEV_BOT_ID":"9110836906",
        "TELEGRAM_DEV_ALLOWED_CHAT_IDS":",".join(ids),
        "TELEGRAM_WEBHOOK_SECRET":secrets.token_urlsafe(48),
        "TELEGRAM_API_BASE_URL":"https://api.telegram.org",
        "TELEGRAM_API_IP":pin,
        "TELEGRAM_FORCE_IPV4":"true",
        "TELEGRAM_HTTP_PROXY":"",
        "TELEGRAM_QUEUE_CONNECTION":"telegram_dev",
        "TELEGRAM_QUEUE_INBOUND":"telegram-dev-inbound",
        "TELEGRAM_QUEUE_BACKGROUND":"telegram-dev-background",
    }
    lines=Path(".env").read_text().splitlines()
    out=[]
    for line in lines:
        match=re.match(r"^\s*(?:export\s+)?([A-Za-z_][A-Za-z0-9_]*)\s*=",line)
        if not match or match[1] not in values: out.append(line)
    out.extend(f"{k}={v}" for k,v in values.items())
    fd=os.open(candidate,os.O_WRONLY|os.O_CREAT|os.O_EXCL,0o600)
    with os.fdopen(fd,"w") as stream: stream.write("\n".join(out)+"\n")
except Exception:
    print("DEV_CANDIDATE_CREATION_FAILED",file=sys.stderr); sys.exit(1)
PY
python3 scripts/check-dev-telegram-transport.py "$candidate" "$private_dir"
# Preserve the original deploy:www-data inode and mode. No config cache sharing.
changed=1
group_may_exist=1
cat "$candidate" > .env
test "$(stat -c '%U:%G:%a' .env)" = 'deploy:www-data:640'
d exec -T phpfpm php artisan config:clear >"$work/config.log" 2>&1
if [ "$had_cache" -eq 1 ]; then d exec -T phpfpm php artisan config:cache >>"$work/config.log" 2>&1; fi
php_phase verify
php_phase register
d restart -t 95 phpfpm queue venue-schedule-queue >"$work/restart.log" 2>&1
d --profile telegram-dev up -d --no-build --no-deps telegram-dev-queue >"$work/worker.log" 2>&1
running=$(d --profile telegram-dev ps --status running --services) || { echo DEV_WORKER_STATE_READ_FAILED; exit 1; }
grep -Fxq telegram-dev-queue <<< "$running" || { echo DEV_WORKER_NOT_RUNNING; exit 1; }
# Verify external endpoint without touching a real user, vote or publication.
python3 - <<'PY'
import json,re,sys,urllib.request,urllib.error
from pathlib import Path
class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self,*args,**kwargs): return None
try:
    secret=re.search(r"^TELEGRAM_WEBHOOK_SECRET=([A-Za-z0-9_-]+)$",Path(".env").read_text(),re.M)[1]
    opener=urllib.request.build_opener(urllib.request.ProxyHandler({}),NoRedirect())
    url="https://dev.mskba.ru/api/integrations/telegram/webhook"
    def probe(signed):
        headers={"Content-Type":"application/json"}
        if signed: headers["X-Telegram-Bot-Api-Secret-Token"]=secret
        req=urllib.request.Request(url,data=b'{"update_id":0}',headers=headers,method="POST")
        try:
            with opener.open(req,timeout=10) as res: return res.status,res.read(1024)
        except urllib.error.HTTPError as error: return error.code,b""
    import time
    def ready_probe(signed):
        for attempt in range(4):
            try:
                status,body=probe(signed)
                print("DEV_WEBHOOK_SIGNED_HTTP" if signed else "DEV_WEBHOOK_UNSIGNED_HTTP",status,flush=True)
                if status not in (502,503,504):
                    return status,body
            except (TimeoutError, urllib.error.URLError) as error:
                print("DEV_WEBHOOK_TRANSPORT",type(error).__name__,flush=True)
                if attempt==3: raise
            if attempt<3: time.sleep(3)
        return status,body
    unsigned_status,_=ready_probe(False)
    assert unsigned_status==403
    status,body=ready_probe(True)
    assert status==200
    assert json.loads(body).get("ok") is True
    print("DEV_SIGNED_WEBHOOK_ENDPOINT_OK")
except Exception as error:
    # Never log the exception message, body, request headers or URLs.
    print("DEV_WEBHOOK_ENDPOINT_PROBE_FAILED",type(error).__name__,file=sys.stderr);sys.exit(1)
PY
webhook_attempted=1
php_phase webhook
running=$(d --profile telegram-dev ps --status running --services) || { echo DEV_WORKER_STATE_READ_FAILED; exit 1; }
grep -Fxq telegram-dev-queue <<< "$running" || { echo DEV_WORKER_NOT_RUNNING; exit 1; }
changed=0
echo 'DEV_TELEGRAM_ACTIVATED_NO_PUBLICATION_SENT'
