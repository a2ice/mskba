set -eu
cd /var/www/mskba-ui
test "$(pwd -P)" = /var/www/mskba-ui
test "$(docker inspect --type container --format '{{.HostConfig.NetworkMode}}' mskba-ui-php)" = none
exec 9>/var/www/mskba-ui-runtime/publish.lock
flock -w 30 9
sha="$1"
case "$sha" in (*[!0-9a-f]*|'') exit 1;; esac
test "${#sha}" = 40
git fetch --no-tags origin refs/heads/preview/1245-venue-court-scene:refs/remotes/origin/preview/1245-venue-court-scene
test "$(git rev-parse refs/remotes/origin/preview/1245-venue-court-scene)" = "$sha"
casefile=resources/views/ui-studio/cases/venue-court-scene.blade.php
css=resources/views/ui-studio/cases/venue-court-scene.css
js=resources/js/ui-studio/venue-court-scene.js
bundle=public/build/venue-court-scene-r1.js
for file in "$casefile" "$css" "$js" "$bundle"; do
  test ! -e "$file" || { echo "Existing scene file; refusing overwrite: $file"; exit 1; }
done
test -f config/ui-studio.php
test -d node_modules/three
test -d node_modules/rolldown
stage=$(mktemp -d "$PWD/.venue-scene.XXXXXX")
backup=/var/www/mskba-ui-runtime/venue-scene-registry-before-"$sha".php
started=0
ok=0
cleanup() {
  if [ "$started" = 1 ] && [ "$ok" != 1 ]; then
    echo "Rollback of venue scene overlay"
    cp -p "$backup" config/ui-studio.php
    rm -f "$casefile" "$css" "$js" "$bundle"
    docker exec mskba-ui-php php artisan config:clear || true
    docker exec mskba-ui-php php artisan view:clear || true
  fi
  rm -rf "$stage"
}
trap cleanup EXIT
git show "$sha:$casefile" > "$stage/case.blade.php"
git show "$sha:$css" > "$stage/scene.css"
git show "$sha:$js" > "$stage/scene.js"
git show "$sha:config/ui-studio.php" > "$stage/candidate.php"
python3 - "$stage" <<'PY'
from pathlib import Path
import sys
stage=Path(sys.argv[1])
registry=Path("config/ui-studio.php").read_text()
if "'venue-court-scene' =>" in registry:
    raise SystemExit("Scene already registered; refusing overwrite")
candidate=(stage/"candidate.php").read_text()
start=candidate.index("        'venue-court-scene' => [")
end=candidate.index("        'catalog-active-filters' => [", start)
needle="    'cases' => [\n"
assert registry.count(needle)==1
(stage/"registry.php").write_text(registry.replace(needle, needle+candidate[start:end], 1))
PY
node --input-type=module - "$stage" <<'JS'
import { rolldown } from 'rolldown';
const stage=process.argv[2];
const build=await rolldown({input:stage+'/scene.js'});
await build.write({file:stage+'/bundle.js',format:'es',minify:true,inlineDynamicImports:true});
JS
test -s "$stage/bundle.js"
test ! -e "$backup"
cp -p config/ui-studio.php "$backup"
started=1
mkdir -p resources/js/ui-studio
install -m 0644 "$stage/case.blade.php" "$casefile"
install -m 0644 "$stage/scene.css" "$css"
install -m 0644 "$stage/scene.js" "$js"
install -m 0644 "$stage/bundle.js" "$bundle"
# Preserve original registry permissions and all other registered cases.
cat "$stage/registry.php" > config/ui-studio.php
docker exec mskba-ui-php php -l config/ui-studio.php
docker exec mskba-ui-php php artisan config:clear
docker exec mskba-ui-php php artisan view:clear
test "$(curl --max-time 12 -sS -o /dev/null -w '%{http_code}' https://ui.mskba.ru/uikit/venue-court-scene)" = 401
ok=1
echo "Venue scene r1 delivered: $sha; registry backup: $backup"

