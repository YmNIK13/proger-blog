#!/usr/bin/env bash
# Integration test of the content recovery tool against a running local stack.
# Usage: tests/recovery/run.sh <env file> <admin login>
set -euo pipefail
cd "$(dirname "$0")/../.."

env_file="${1:?env file}"
author="${2:?author login}"
work="$(mktemp -d)"
container=""
cleanup() {
    [ -z "$container" ] || docker rm -f "$container" >/dev/null 2>&1 || true
    rm -rf "$work" 2>/dev/null || true
}
trap cleanup EXIT
chmod 755 "$work"
mkdir "$work/input" "$work/report"
chmod 777 "$work/report"

compose=(docker compose --env-file "$env_file" -f docker-compose.prod.yml)
# One long-lived CLI container instead of a new one for every command.
container="$("${compose[@]}" run -d --rm -v "$work/input:/recovery/input:ro" -v "$work/report:/recovery/report" cli sleep 900 2>/dev/null | tail -n 1)"
wp() { docker exec "$container" wp --require=/app/tools/content-recovery/load.php "$@" 2>/dev/null; }
recover() { wp proger-recovery run --dump=/recovery/input/dump.sql.gz --uploads=/recovery/input/uploads --report=/recovery/report "$@"; }
assert() { if [ "$2" = "$3" ]; then echo "ok    $1"; else echo "FAIL  $1: expected [$2], got [$3]"; exit 1; fi; }
report() { jq -c "$1" "$work/report/report.json"; }

php tests/recovery/make-fixture.php "$work/input"
posts_before="$(wp post list --post_type=any --post_status=any --format=count)"

echo "== Dry run"
recover | tail -n 1
assert "nothing was written" "$posts_before" "$(wp post list --post_type=any --post_status=any --format=count)"
assert "accepted articles" '[10,11]' "$(jq -c .approved_posts "$work/report/decisions.candidate.json")"
assert "accepted attachments" '[20,21]' "$(jq -c .approved_attachments "$work/report/decisions.candidate.json")"
assert "attack records rejected" '["reject","reject"]' "$(report '[.records["100"].status, .records["101"].status]')"
assert "page, draft, injected, modified, back-dated: review" '["review"]' "$(report '[.records["12","13","14","15","103"].status] | unique')"
assert "injected script reported" 'true' "$(report '.records["14"].content_findings | any(startswith("script element"))')"
assert "hidden links reported" 'true' "$(report '.records["14"].content_findings | any(startswith("hidden content"))')"
assert "code samples are not findings" 'null' "$(report '.records["10"].content_findings')"
assert "PHP in attached JPEG rejected" 'true' "$(report '.records["22"].reasons | any(startswith("embedded code"))')"
assert "path traversal rejected" '"reject"' "$(report '.records["23"].status')"
assert "stray files rejected" '["reject"]' "$(report '[.files["2026/07/dropper.jpg","2026/07/shell.php","2026/07/fake.jpg","2026/07/unclaimed.jpg"].status] | unique')"
assert "SQL objects ignored" '{"trigger":1,"procedure":1}' "$(report .summary.ignored_sql_objects)"
assert "external menu link dropped" '["DevOps","Nginx"]' "$(report '[.menus.Main.items[].title]')"

echo "== Import without review is refused"
if recover --apply --author="$author" --decisions=/recovery/report/decisions.candidate.json >/dev/null; then echo "FAIL  unreviewed decisions accepted"; exit 1; fi
echo "ok    reviewed_by is required"

echo "== Import"
# Legacy ID 20 is taken: the attachment has to get another ID and stay linked.
[ -n "$(wp post list --post_type=any --post_status=any --meta_key=_proger_legacy_id --meta_value=20 --field=ID)" ] \
    || wp eval 'wp_insert_post(["import_id" => 20, "post_title" => "occupies ID 20", "post_status" => "draft"]);'
jq '.reviewed_by = "ci" | .approved_posts += [12, 14, 100] | .approved_attachments += [22] | .approved_menus = ["Main"]' \
    "$work/report/decisions.candidate.json" > "$work/input/decisions.json"
chmod 644 "$work/input/decisions.json"
recover --apply --author="$author" --decisions=/recovery/input/decisions.json >/dev/null && { echo "FAIL  refused records must be reported"; exit 1; }
import() { jq -c "$1" "$work/report/report.import.json"; }
assert "refused: 14 (injected), 100 (type), 22 (infected)" '3' "$(import '.import.errors | length')"
jq '.approved_posts -= [14, 100] | .approved_attachments -= [22]' "$work/input/decisions.json" > "$work/input/decisions.ok.json"
chmod 644 "$work/input/decisions.ok.json"
recover --apply --author="$author" --decisions=/recovery/input/decisions.ok.json >/dev/null
assert "second run creates nothing" '{"terms_existing":4,"attachments_existing":2,"posts_existing":3,"menus_existing":1}' "$(import .import.stats)"

id="$(import '.import.post_map["10"]')"
image="$(import '.import.post_map["20"]')"
assert "slug" "nashtuvannia-nginx" "$(wp post get "$id" --field=post_name)"
assert "publication date" "2026-01-15 12:00:00" "$(wp post get "$id" --field=post_date)"
assert "modification date" "2026-05-10 18:30:00" "$(wp post get "$id" --field=post_modified)"
assert "category" "devops" "$(wp post term list "$id" category --field=slug)"
assert "category parent" "server" "$(wp eval 'echo get_term(get_term_by("slug", "devops", "category")->parent)->slug;')"
assert "tag" "nginx" "$(wp post term list "$id" post_tag --field=slug)"
assert "featured image" "$(import '.import.post_map["21"]')" "$(wp post meta get "$id" _thumbnail_id)"
assert "SEO description" 'Опис "Nginx" для пошуку' "$(wp post meta get "$id" _yoast_wpseo_metadesc)"
assert "unknown meta dropped" "" "$(wp post meta get "$id" _evil || true)"
assert "code sample is byte-identical" "$(sha256sum < "$work/input/expected-code.txt")" \
    "$(wp eval "foreach (parse_blocks(get_post($id)->post_content) as \$b) { if (\$b['blockName'] === 'proger-blog/code') { echo \$b['attrs']['content']; } }" | sha256sum)"
assert "entity-encoded sample kept" "1" "$(wp post get "$id" --field=post_content | grep -c "&lt;?php echo 'приклад'; ?&gt;")"
[ "$image" != 20 ] && echo "ok    ID collision resolved (20 -> $image)" || { echo "FAIL  ID 20 was reused"; exit 1; }
assert "image ID mapped in the class" "1" "$(wp post get "$id" --field=post_content | grep -c "wp-image-$image\"")"
assert "image ID mapped in the block" "1" "$(wp post get "$id" --field=post_content | grep -c "wp:image {\"id\":$image,")"
base="$(wp option get home)"
assert "internal links point to the new host" "0" "$(wp post get "$id" --field=post_content | grep -c 'proger.click' || true)"
for path in /nashtuvannia-nginx/ /git-basics/ /about/ /category/server/devops/ /tag/nginx/ \
    /app/uploads/2026/01/nginx-setup.jpg /app/uploads/2026/01/nginx-setup-300x200.jpg /app/uploads/2026/01/nginx-setup-333x222.jpg; do
    assert "GET $path" 200 "$(curl -s -o /dev/null -w '%{http_code}' "$base$path")"
done
assert "infected file absent" 404 "$(curl -s -o /dev/null -w '%{http_code}' "$base/app/uploads/2026/01/infected.jpg")"
assert "menu items" '["DevOps","Nginx"]' "$(wp menu item list Main --format=json | jq -c '[.[].title]')"
recover --apply --update --author="$author" --decisions=/recovery/input/decisions.ok.json >/dev/null
assert "--update rewrites articles in place" '{"terms_existing":4,"attachments_existing":2,"posts_updated":3,"menus_existing":1}' "$(import .import.stats)"
assert "dates survive --update" "2026-05-10 18:30:00" "$(wp post get "$id" --field=post_modified)"
echo "Recovery test passed"
