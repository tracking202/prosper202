#!/bin/bash
# Live pass for the Setup family (U4): every form driven over HTTP, and the
# database read after every step.
#
# A form that looks right and posts the wrong field is the failure a
# screenshot cannot see, so each step here does three things: it reads the
# rendered page and asserts the fields it is about to post are really in the
# form (under the names the handler reads), it posts them, and it reads the
# row the handler wrote. Refusals are asserted positively — the sentence the
# handler says, next to its field — and by the row that was NOT written: "not
# succeeded" is not "refused" (CLAUDE.md, Verify your assumptions).
#
# --- environment -------------------------------------------------------
# P202_DB must be a SCRATCH database: this pass TRUNCATEs every setup table,
# and 202_clicks_rotator, whose rows name the redirector ids it starts again
# (rotator-breakdown.sh counted earlier runs' clicks under them).
# Artifacts go under P202_OUT_DIR, or the instance's P202_EVAL_RUNTIME_DIR.
# The guard below refuses a name that does not read as disposable.
BASE=${P202_BASE:-http://127.0.0.1:8097}
DB=${P202_DB:-p202_test}
DB_USER=${P202_DB_USER:-root}
DB_PASS=${P202_DB_PASS:-}
P202_USER=${P202_USER:-evalci}
P202_PASS=${P202_PASS:-}

if [ -z "$P202_PASS" ]; then
    echo "P202_PASS is not set: this pass logs in as $P202_USER and needs its password." >&2
    exit 2
fi
# shellcheck source=tests/live/guard.sh
. "$(dirname "${BASH_SOURCE[0]}")/guard.sh"
p202_require_scratch_db "$DB" || exit 2

MYSQL_ARGS=(-u "$DB_USER")
[ -n "$DB_PASS" ] && MYSQL_ARGS+=("-p$DB_PASS")
mysql_q() { mysql "${MYSQL_ARGS[@]}" "$@"; }
# -----------------------------------------------------------------------

# shellcheck source=tests/live/out-dir.sh
. "$(dirname "${BASH_SOURCE[0]}")/out-dir.sh"
p202_out_dir setup-pages || exit 2
JAR="$OUT/jar"
PASS=0; FAIL=0
Q() { mysql_q -N "$DB" -e "$1"; }

say()  { printf '\n\033[1m== %s\033[0m\n' "$1"; }
ok()   { PASS=$((PASS+1)); printf '  \033[32mPASS\033[0m %s\n' "$1"; }
bad()  { FAIL=$((FAIL+1)); printf '  \033[31mFAIL\033[0m %s\n' "$1"; }
has()  { if grep -qF -- "$2" "$1"; then ok "$3"; else bad "$3"; fi; }
hasnt(){ if grep -qF -- "$2" "$1"; then bad "$3"; else ok "$3"; fi; }
eq()   { if [ "$1" = "$2" ]; then ok "$3"; else bad "$3 (got '$1' want '$2')"; fi; }
# What the page said: flashes and the sentences under fields.
msgs() { grep -oE '<div class="p202-flash__body">[^<]*|<div class="invalid-feedback[^"]*">[^<]*' "$1" \
           | sed -E 's/<[^>]*>//' | sed 's/^/    | /'; }

# The sentence under a field: the invalid-feedback that follows the control
# carrying id="$2". Asserting the sentence is merely on the page would pass
# with the message in a flash at the top; the standard puts it by its field.
field_error() { # file id sentence label
  if python3 - "$1" "$2" "$3" <<'PY'
import html as entities, re, sys
html = open(sys.argv[1], encoding='utf-8', errors='replace').read()
field, sentence = sys.argv[2], sys.argv[3]
m = re.search(r'<(input|select|textarea)[^>]*\bid="' + re.escape(field) + r'"[^>]*>', html)
if not m:
    sys.exit(1)
control = m.group(0)
if 'is-invalid' not in control:
    sys.exit(2)
rest = html[m.end():m.end() + 4000]
fb = re.search(r'<div class="invalid-feedback[^"]*">([^<]*)</div>', rest)
sys.exit(0 if fb and sentence in entities.unescape(fb.group(1)) else 3)
PY
  then ok "$4"; else bad "$4 (no '$3' under #$2)"; fi
}

# The form that posts carries the field: the named control sits between the
# <form> that contains marker $2 and its </form>.
form_has() { # file marker name label
  if python3 - "$1" "$2" "$3" <<'PY'
import re, sys
html = open(sys.argv[1], encoding='utf-8', errors='replace').read()
marker, name = sys.argv[2], sys.argv[3]
for m in re.finditer(r'<form\b[^>]*>(.*?)</form>', html, re.S):
    body = m.group(0)
    if marker in body and re.search(r'name="' + re.escape(name) + r'"', body):
        sys.exit(0)
sys.exit(1)
PY
  then ok "$4"; else bad "$4"; fi
}

# The page's shell and PHP hygiene, for every page this pass loads.
clean() { # file label
  hasnt "$1" "Fatal error" "$2: no PHP fatal"
  hasnt "$1" "Warning:" "$2: no PHP warning"
  hasnt "$1" "Notice:" "$2: no PHP notice"
  hasnt "$1" "Deprecated:" "$2: no PHP deprecation"
  has "$1" "p202-shell-v2" "$2: renders on the v2 shell"
}

SETUP="$BASE/tracking202/setup"
AJAX="$BASE/tracking202/ajax"
get() { curl -sS -b "$JAR" -c "$JAR" -L "$1" -o "$2" -w '%{http_code}' > "$OUT/.code"; }
token_of() { grep -oE 'name="token" value="[^"]+"' "$1" | head -1 | sed 's/.*value="//; s/"//'; }
# POST a form. -w reports the redirect count, so a PRG success (1 redirect)
# and an error re-render (0) are told apart rather than hidden by -L.
post() { # url out args...
  local url="$1" out="$2"; shift 2
  curl -sS -b "$JAR" -c "$JAR" -L "$url" "$@" -o "$out" \
    -w "%{num_redirects} %{http_code}" > "$OUT/.w"
  LAST_REDIRECTS=$(cut -d' ' -f1 "$OUT/.w"); LAST_CODE=$(cut -d' ' -f2 "$OUT/.w")
  printf '    redirects=%s final=%s\n' "$LAST_REDIRECTS" "$LAST_CODE"
}
# An AJAX endpoint: no redirects followed, the status and body kept.
ajax() { # url out args...
  local url="$1" out="$2"; shift 2
  curl -sS -b "$JAR" -c "$JAR" "$url" "$@" -o "$out" -w '%{http_code}' > "$OUT/.code"
  LAST_CODE=$(cat "$OUT/.code")
}

mysql_q "$DB" -e "TRUNCATE 202_aff_networks; TRUNCATE 202_aff_campaigns; TRUNCATE 202_ppc_networks;
  TRUNCATE 202_ppc_accounts; TRUNCATE 202_ppc_account_pixels; TRUNCATE 202_ppc_network_variables;
  TRUNCATE 202_landing_pages; TRUNCATE 202_text_ads; TRUNCATE 202_rotators; TRUNCATE 202_rotator_rules;
  TRUNCATE 202_rotator_rules_criteria; TRUNCATE 202_rotator_rules_redirects; TRUNCATE 202_trackers;
  TRUNCATE 202_clicks_rotator;"
OWNER=$(Q "SELECT user_id FROM 202_users WHERE user_name='$P202_USER'")

say "login"
curl -sS -c "$JAR" -b "$JAR" "$BASE/202-login.php" -o "$OUT/login.html"
LT=$(token_of "$OUT/login.html")
curl -sS -c "$JAR" -b "$JAR" -L "$BASE/202-login.php" \
  --data-urlencode "token=$LT" --data-urlencode "user_name=$P202_USER" \
  --data-urlencode "user_pass=$P202_PASS" -o "$OUT/pl.html"
get "$BASE/tracking202/setup/" "$OUT/home.html"
hasnt "$OUT/home.html" 'name="user_pass"' "session established"

# ─── Every page renders ─────────────────────────────────────────────────
say "every page renders on the v2 shell, with no PHP noise"
for page in aff_networks ppc_accounts aff_campaigns landing_pages text_ads rotator get_trackers \
            get_postback get_simple_landing_code get_adv_landing_code get_dynamic_smart_component_code; do
  get "$SETUP/$page.php" "$OUT/$page.html"
  eq "$(cat "$OUT/.code")" "200" "$page answers 200"
  clean "$OUT/$page.html" "$page"
done
get "$SETUP/" "$OUT/index.html"
has "$OUT/index.html" 'id="ppc_network_name"' "the Setup index lands on Traffic Sources"
get "$SETUP/get_landing_code.php" "$OUT/glc.html"
has "$OUT/glc.html" 'get_simple_landing_code' "Get LP Code lands on the simple code page"

# ─── Campaign categories ────────────────────────────────────────────────
say "categories: the form posts what the handler reads"
P="$OUT/aff_networks.html"
form_has "$P" 'aff_network_name' token "the category form carries the session token"
form_has "$P" 'id="aff_network_name"' aff_network_name "and the name field"
has "$P" "p202-empty" "an empty account shows the empty state"

say "categories: a bad token writes nothing and says why"
post "$SETUP/aff_networks.php" "$OUT/n-csrf.html" --data-urlencode "token=wrong" --data-urlencode "aff_network_name=Forged"
msgs "$OUT/n-csrf.html"
has "$OUT/n-csrf.html" "Invalid token, please reload the page and try again." "the token refusal is said"
eq "$(Q 'SELECT COUNT(*) FROM 202_aff_networks')" "0" "no category was written"

say "categories: an empty name is refused under its field"
get "$SETUP/aff_networks.php" "$P"; T=$(token_of "$P")
post "$SETUP/aff_networks.php" "$OUT/n-empty.html" --data-urlencode "token=$T" --data-urlencode "aff_network_name=  "
msgs "$OUT/n-empty.html"
field_error "$OUT/n-empty.html" aff_network_name "Type in the name of your campaign's category." "the sentence sits under the name field"
eq "$(Q 'SELECT COUNT(*) FROM 202_aff_networks')" "0" "still no category"

say "categories: create, edit, delete"
post "$SETUP/aff_networks.php" "$OUT/n-add.html" --data-urlencode "token=$T" --data-urlencode "aff_network_name=EVAL Offer Network"
msgs "$OUT/n-add.html"
eq "$LAST_REDIRECTS" "1" "a successful add redirects (post-redirect-get)"
eq "$(Q "SELECT COUNT(*) FROM 202_aff_networks WHERE aff_network_name='EVAL Offer Network' AND user_id=$OWNER AND aff_network_deleted=0")" "1" "the category row was written"
has "$OUT/n-add.html" "EVAL Offer Network" "the list shows it"
NET=$(Q "SELECT aff_network_id FROM 202_aff_networks WHERE aff_network_name='EVAL Offer Network'")
get "$SETUP/aff_networks.php?edit_aff_network_id=$NET" "$P"; T=$(token_of "$P")
has "$P" 'value="EVAL Offer Network"' "the edit form is filled"
post "$SETUP/aff_networks.php?edit_aff_network_id=$NET" "$OUT/n-edit.html" --data-urlencode "token=$T" --data-urlencode "aff_network_name=EVAL Network Renamed"
eq "$(Q "SELECT aff_network_name FROM 202_aff_networks WHERE aff_network_id=$NET")" "EVAL Network Renamed" "the edit was saved to the same row"
eq "$(Q 'SELECT COUNT(*) FROM 202_aff_networks')" "1" "and no second row appeared"
post "$SETUP/aff_networks.php" "$OUT/n-add2.html" --data-urlencode "token=$T" --data-urlencode "aff_network_name=Doomed Network"
DOOMED=$(Q "SELECT aff_network_id FROM 202_aff_networks WHERE aff_network_name='Doomed Network'")
get "$SETUP/aff_networks.php?delete_aff_network_id=$DOOMED&delete_aff_network_name=Doomed&token=wrong" "$OUT/n-del-csrf.html"
eq "$(Q "SELECT aff_network_deleted FROM 202_aff_networks WHERE aff_network_id=$DOOMED")" "0" "a delete with a bad token deletes nothing"
get "$SETUP/aff_networks.php" "$P"; T=$(token_of "$P")
has "$P" "delete_aff_network_id" "the list offers remove"
get "$SETUP/aff_networks.php?delete_aff_network_id=$DOOMED&delete_aff_network_name=Doomed&token=$T" "$OUT/n-del.html"
msgs "$OUT/n-del.html"
eq "$(Q "SELECT aff_network_deleted FROM 202_aff_networks WHERE aff_network_id=$DOOMED")" "1" "remove soft-deletes the category"

# ─── Traffic sources, accounts, pixels, variables ───────────────────────
say "traffic sources: the add form carries the token (it did not before U4)"
P="$OUT/ppc_accounts.html"
get "$SETUP/ppc_accounts.php" "$P"; T=$(token_of "$P")
form_has "$P" 'id="ppc_network_name"' token "the traffic-source form carries the session token"
post "$SETUP/ppc_accounts.php" "$OUT/s-csrf.html" --data-urlencode "token=wrong" --data-urlencode "ppc_network_name=Forged Source"
has "$OUT/s-csrf.html" "Invalid or expired form token" "a bad token is refused in words"
eq "$(Q 'SELECT COUNT(*) FROM 202_ppc_networks')" "0" "and writes nothing"
post "$SETUP/ppc_accounts.php" "$OUT/s-empty.html" --data-urlencode "token=$T" --data-urlencode "ppc_network_name="
field_error "$OUT/s-empty.html" ppc_network_name "Type in the name the traffic source." "an empty source name is refused under its field"
post "$SETUP/ppc_accounts.php" "$OUT/s-add.html" --data-urlencode "token=$T" --data-urlencode "ppc_network_name=EVAL Search Ads"
msgs "$OUT/s-add.html"
eq "$(Q "SELECT COUNT(*) FROM 202_ppc_networks WHERE ppc_network_name='EVAL Search Ads' AND user_id=$OWNER")" "1" "the traffic source was written"
SRC=$(Q "SELECT ppc_network_id FROM 202_ppc_networks WHERE ppc_network_name='EVAL Search Ads'")

say "traffic sources: rename"
SRC_EDIT="$SETUP/ppc_accounts.php?edit_ppc_network_id=$SRC&edit_ppc_network_name=EVAL+Search+Ads"
get "$SRC_EDIT" "$P"; T=$(token_of "$P")
form_has "$P" 'id="ppc_network_name"' ppc_network_id "the rename form posts the source's id"
has "$P" 'value="EVAL Search Ads"' "the rename form is filled"
for name in "EVAL Search Ads Renamed" "EVAL Search Ads"; do
  post "$SRC_EDIT" "$OUT/s-rename.html" --data-urlencode "token=$T" --data-urlencode "ppc_network_id=$SRC" --data-urlencode "ppc_network_name=$name"
  eq "$LAST_REDIRECTS" "1" "renaming to '$name' redirects (post-redirect-get)"
  eq "$(Q "SELECT CONCAT(user_id,'|',ppc_network_name) FROM 202_ppc_networks WHERE ppc_network_id=$SRC")" "$OWNER|$name" "the rename was saved to the same row, still the account's"
done
eq "$(Q 'SELECT COUNT(*) FROM 202_ppc_networks')" "1" "and no second row appeared"

say "traffic sources: an account with a pixel"
get "$SETUP/ppc_accounts.php" "$P"; T=$(token_of "$P")
for f in ppc_network_id ppc_account_name do_edit_ppc_account 'pixel_type_id[]' 'pixel_code[]' 'pixel_id[]' token; do
  form_has "$P" 'id="ppc_account_name"' "$f" "the account form posts $f"
done
post "$SETUP/ppc_accounts.php" "$OUT/a-noname.html" --data-urlencode "token=$T" --data-urlencode "ppc_network_id=$SRC" \
  --data-urlencode "ppc_account_name=" --data-urlencode "do_edit_ppc_account=1" \
  --data-urlencode "pixel_type_id[]=" --data-urlencode "pixel_code[]=" --data-urlencode "pixel_id[]="
field_error "$OUT/a-noname.html" ppc_account_name "What is the username for this account?" "an unnamed account is refused under its field"
eq "$(Q 'SELECT COUNT(*) FROM 202_ppc_accounts')" "0" "no account written"
post "$SETUP/ppc_accounts.php" "$OUT/a-add.html" --data-urlencode "token=$T" --data-urlencode "ppc_network_id=$SRC" \
  --data-urlencode "ppc_account_name=eval-account-1" --data-urlencode "do_edit_ppc_account=1" \
  --data-urlencode "pixel_type_id[]=1" --data-urlencode "pixel_code[]=https://pixel.example/p.gif" --data-urlencode "pixel_id[]="
eq "$(Q "SELECT COUNT(*) FROM 202_ppc_accounts WHERE ppc_account_name='eval-account-1' AND ppc_network_id=$SRC")" "1" "the account was written under its source"
ACC=$(Q "SELECT ppc_account_id FROM 202_ppc_accounts WHERE ppc_account_name='eval-account-1'")
eq "$(Q "SELECT CONCAT(pixel_type_id,'|',pixel_code) FROM 202_ppc_account_pixels WHERE ppc_account_id=$ACC")" "1|https://pixel.example/p.gif" "and its pixel, type and code"
PIX=$(Q "SELECT pixel_id FROM 202_ppc_account_pixels WHERE ppc_account_id=$ACC")
get "$SETUP/ppc_accounts.php?edit_ppc_account_id=$ACC" "$P"; T=$(token_of "$P")
has "$P" 'https://pixel.example/p.gif' "editing the account shows its pixel"
has "$P" "value=\"$PIX\"" "with the pixel id, so a save updates rather than duplicates it"
post "$SETUP/ppc_accounts.php?edit_ppc_account_id=$ACC" "$OUT/a-edit.html" --data-urlencode "token=$T" --data-urlencode "ppc_network_id=$SRC" \
  --data-urlencode "ppc_account_name=eval-account-renamed" --data-urlencode "do_edit_ppc_account=1" \
  --data-urlencode "pixel_type_id[]=1" --data-urlencode "pixel_code[]=https://pixel.example/p2.gif" --data-urlencode "pixel_id[]=$PIX"
eq "$(Q "SELECT ppc_account_name FROM 202_ppc_accounts WHERE ppc_account_id=$ACC")" "eval-account-renamed" "the account edit was saved"
eq "$(Q "SELECT COUNT(*) FROM 202_ppc_account_pixels WHERE ppc_account_id=$ACC")" "1" "the pixel was updated in place"
eq "$(Q "SELECT pixel_code FROM 202_ppc_account_pixels WHERE ppc_account_id=$ACC")" "https://pixel.example/p2.gif" "with its new code"

say "traffic sources: a Raw pixel is the same bytes after every save"
# \n and \\ inside a script. The edit form read a Raw pixel through
# stripslashes(), so each save of the account, changing nothing, wrote it
# back a level of backslashes shorter. Each save here submits the account
# form's own fields, as the page rendered them (form-body.py).
FORM_BODY="$(dirname "${BASH_SOURCE[0]}")/form-body.py"
RAW='<script>var s = "line\nbreak", p = "C:\\dir\\f", q = '"'"'it\'"'"'s'"'"';</script>'
RAW_HEX=$(printf '%s' "$RAW" | od -An -tx1 | tr -d ' \n' | tr 'a-f' 'A-F')
get "$SETUP/ppc_accounts.php?edit_ppc_account_id=$ACC" "$P"
python3 "$FORM_BODY" "$P" ppc_account_name "pixel_type_id[]=5" "pixel_code[]=$RAW" > "$OUT/.body" || bad "the account form is on the edit page"
post "$SETUP/ppc_accounts.php?edit_ppc_account_id=$ACC" "$OUT/raw-0.html" --data-binary "@$OUT/.body"
eq "$(Q "SELECT HEX(pixel_code) FROM 202_ppc_account_pixels WHERE ppc_account_id=$ACC AND pixel_type_id=5")" "$RAW_HEX" "the Raw pixel is stored as typed"
for n in 1 2; do
  get "$SETUP/ppc_accounts.php?edit_ppc_account_id=$ACC" "$P"
  python3 "$FORM_BODY" "$P" ppc_account_name > "$OUT/.body" || bad "the account form is on the edit page"
  post "$SETUP/ppc_accounts.php?edit_ppc_account_id=$ACC" "$OUT/raw-$n.html" --data-binary "@$OUT/.body"
  eq "$LAST_REDIRECTS" "1" "save $n of the form as shown is accepted"
  eq "$(Q "SELECT HEX(pixel_code) FROM 202_ppc_account_pixels WHERE ppc_account_id=$ACC")" "$RAW_HEX" "and leaves the Raw pixel the same bytes"
done
eq "$(Q "SELECT COUNT(*) FROM 202_ppc_account_pixels WHERE ppc_account_id=$ACC")" "1" "still one pixel"

say "traffic sources: the only pixel can be removed"
# The form's first row has no remove button: clearing its code removes the
# pixel. The handler built its DELETE only inside the branch for a listed
# pixel, so with none listed nothing was deleted and the pixel kept firing.
get "$SETUP/ppc_accounts.php?edit_ppc_account_id=$ACC" "$P"
python3 "$FORM_BODY" "$P" ppc_account_name "pixel_code[]=" > "$OUT/.body" || bad "the account form is on the edit page"
post "$SETUP/ppc_accounts.php?edit_ppc_account_id=$ACC" "$OUT/rm.html" --data-binary "@$OUT/.body"
msgs "$OUT/rm.html"
eq "$LAST_REDIRECTS" "1" "the save is accepted"
eq "$(Q "SELECT COUNT(*) FROM 202_ppc_account_pixels WHERE ppc_account_id=$ACC")" "0" "and the account has no pixel left"
get "$SETUP/ppc_accounts.php?edit_ppc_account_id=$ACC" "$P"
hasnt "$P" 'C:\\dir' "editing the account shows no pixel code"

say "traffic sources: a pixel code with no type is refused, not dropped"
python3 "$FORM_BODY" "$P" ppc_account_name "pixel_type_id[]=" "pixel_code[]=https://pixel.example/typeless.gif" > "$OUT/.body"
post "$SETUP/ppc_accounts.php?edit_ppc_account_id=$ACC" "$OUT/typeless.html" --data-binary "@$OUT/.body"
msgs "$OUT/typeless.html"
has "$OUT/typeless.html" "A pixel code needs its pixel type" "the refusal is said"
has "$OUT/typeless.html" "https://pixel.example/typeless.gif" "keeping the code that was typed"
eq "$(Q "SELECT COUNT(*) FROM 202_ppc_account_pixels WHERE ppc_account_id=$ACC")" "0" "and storing nothing"

# Put the pixel back for the passes below.
python3 "$FORM_BODY" "$P" ppc_account_name "pixel_type_id[]=1" "pixel_code[]=https://pixel.example/p2.gif" > "$OUT/.body"
post "$SETUP/ppc_accounts.php?edit_ppc_account_id=$ACC" "$OUT/restore.html" --data-binary "@$OUT/.body"
eq "$(Q "SELECT pixel_code FROM 202_ppc_account_pixels WHERE ppc_account_id=$ACC")" "https://pixel.example/p2.gif" "(the image pixel is back)"

say "traffic sources: an account moved to another source queues its clicks for the report rollup"
# A click's report row keeps the source it was rolled up under, and the
# breakdowns group by it (CLAUDE.md #31): a move queues the account's clicks
# for the cron job's re-roll; a save that keeps the source queues nothing.
eq "$(Q "SELECT COUNT(*) FROM 202_dirty_hours WHERE ppc_account_id=$ACC")" "0" "the saves above, which kept the source, queued nothing"
Q "INSERT INTO 202_ppc_networks (user_id, ppc_network_name, ppc_network_time) VALUES ($OWNER, 'EVAL Moved Source', UNIX_TIMESTAMP())"
SRC2=$(Q "SELECT ppc_network_id FROM 202_ppc_networks WHERE ppc_network_name='EVAL Moved Source'")
get "$SETUP/ppc_accounts.php?edit_ppc_account_id=$ACC" "$P"
python3 "$FORM_BODY" "$P" ppc_account_name "ppc_network_id=$SRC2" > "$OUT/.body" || bad "the account form is on the edit page"
post "$SETUP/ppc_accounts.php?edit_ppc_account_id=$ACC" "$OUT/a-move.html" --data-binary "@$OUT/.body"
msgs "$OUT/a-move.html"
eq "$(Q "SELECT ppc_network_id FROM 202_ppc_accounts WHERE ppc_account_id=$ACC")" "$SRC2" "the account moved to the other source"
eq "$(Q "SELECT CONCAT(aff_campaign_id,'|',click_time_from,'|',processed+0) FROM 202_dirty_hours WHERE ppc_account_id=$ACC AND user_id=$OWNER")" "0|0|0" \
   "and every click it has up to now is queued for the report rollup"
# Back under its source for the passes below.
get "$SETUP/ppc_accounts.php?edit_ppc_account_id=$ACC" "$P"
python3 "$FORM_BODY" "$P" ppc_account_name "ppc_network_id=$SRC" > "$OUT/.body"
post "$SETUP/ppc_accounts.php?edit_ppc_account_id=$ACC" "$OUT/a-move-back.html" --data-binary "@$OUT/.body"
eq "$(Q "SELECT ppc_network_id FROM 202_ppc_accounts WHERE ppc_account_id=$ACC")" "$SRC" "(the account is back under its source)"
Q "DELETE FROM 202_dirty_hours WHERE user_id=$OWNER"
Q "DELETE FROM 202_ppc_networks WHERE ppc_network_id=$SRC2"

say "traffic sources: custom variables (a token is required now)"
ajax "$AJAX/custom_variables.php" "$OUT/v-csrf.txt" --data-urlencode "post_vars=1" --data-urlencode "ppc_network_id=$SRC" \
  --data-urlencode "vars[0][id]=false" --data-urlencode "vars[0][name]=Forged" --data-urlencode "vars[0][parameter]=f" --data-urlencode "vars[0][placeholder]={f}"
eq "$LAST_CODE" "403" "a variables save without the token is answered 403"
has "$OUT/v-csrf.txt" "Invalid token" "and says why"
eq "$(Q 'SELECT COUNT(*) FROM 202_ppc_network_variables')" "0" "and writes nothing"
ajax "$AJAX/custom_variables.php" "$OUT/v-ok.txt" --data-urlencode "token=$T" --data-urlencode "post_vars=1" --data-urlencode "ppc_network_id=$SRC" \
  --data-urlencode "vars[0][id]=false" --data-urlencode "vars[0][name]=Keyword" --data-urlencode "vars[0][parameter]=kw" --data-urlencode "vars[0][placeholder]={keyword}"
has "$OUT/v-ok.txt" "DONE" "a variables save with the token is accepted"
eq "$(Q "SELECT CONCAT(name,'|',parameter,'|',placeholder) FROM 202_ppc_network_variables WHERE ppc_network_id=$SRC AND deleted=0")" "Keyword|kw|{keyword}" "the variable row was written"
get "$SETUP/ppc_accounts.php" "$P"
has "$P" '{keyword}' "the page carries the saved variable for the editor"

# ─── Campaigns ──────────────────────────────────────────────────────────
say "campaigns: the form posts what the handler reads"
P="$OUT/aff_campaigns.html"
get "$SETUP/aff_campaigns.php" "$P"; T=$(token_of "$P")
for f in token aff_campaign_id aff_network_id aff_campaign_name aff_campaign_url aff_campaign_payout aff_campaign_cloaking dni_id dni_offer_id; do
  form_has "$P" 'id="aff_campaign_name"' "$f" "the campaign form posts $f"
done
post "$SETUP/aff_campaigns.php" "$OUT/c-bad.html" --data-urlencode "token=$T" --data-urlencode "aff_campaign_id=" \
  --data-urlencode "aff_network_id=$NET" --data-urlencode "aff_campaign_name=EVAL Campaign A" \
  --data-urlencode "aff_campaign_url=example.com/offer" --data-urlencode "aff_campaign_payout=abc" --data-urlencode "aff_campaign_cloaking=0"
msgs "$OUT/c-bad.html"
field_error "$OUT/c-bad.html" aff_campaign_payout "Please enter in a numeric number for the payout." "a non-numeric payout is refused under its field"
field_error "$OUT/c-bad.html" aff_campaign_url "must start with http:// or https://" "a scheme-less URL is refused under its field"
has "$OUT/c-bad.html" 'value="EVAL Campaign A"' "what was typed is kept"
eq "$(Q 'SELECT COUNT(*) FROM 202_aff_campaigns')" "0" "no campaign was written"
post "$SETUP/aff_campaigns.php" "$OUT/c-csrf.html" --data-urlencode "token=wrong" --data-urlencode "aff_campaign_id=" \
  --data-urlencode "aff_network_id=$NET" --data-urlencode "aff_campaign_name=Forged" \
  --data-urlencode "aff_campaign_url=https://example.com/" --data-urlencode "aff_campaign_payout=1" --data-urlencode "aff_campaign_cloaking=0"
has "$OUT/c-csrf.html" "Invalid or expired form token" "a bad token is refused in words"
eq "$(Q 'SELECT COUNT(*) FROM 202_aff_campaigns')" "0" "and writes nothing"
post "$SETUP/aff_campaigns.php" "$OUT/c-add.html" --data-urlencode "token=$T" --data-urlencode "aff_campaign_id=" \
  --data-urlencode "aff_network_id=$NET" --data-urlencode "aff_campaign_name=EVAL Campaign A" \
  --data-urlencode "aff_campaign_url=https://offer.example/?sub=[[subid]]" --data-urlencode "aff_campaign_payout=12.50" \
  --data-urlencode "aff_campaign_cloaking=1" --data-urlencode "dni_id=" --data-urlencode "dni_offer_id="
msgs "$OUT/c-add.html"
eq "$LAST_REDIRECTS" "1" "a successful add redirects"
eq "$(Q "SELECT CONCAT(aff_network_id,'|',aff_campaign_url,'|',aff_campaign_payout,'|',aff_campaign_cloaking) FROM 202_aff_campaigns WHERE aff_campaign_name='EVAL Campaign A'")" \
   "$NET|https://offer.example/?sub=[[subid]]|12.50|1" "category, URL, payout and cloaking were stored as posted"
CAMP=$(Q "SELECT aff_campaign_id FROM 202_aff_campaigns WHERE aff_campaign_name='EVAL Campaign A'")
eq "$(Q "SELECT aff_campaign_id_public > 0 FROM 202_aff_campaigns WHERE aff_campaign_id=$CAMP")" "1" "the campaign got its public id"
get "$SETUP/aff_campaigns.php?edit_aff_campaign_id=$CAMP" "$P"; T=$(token_of "$P")
has "$P" 'value="EVAL Campaign A"' "the edit form is filled"
post "$SETUP/aff_campaigns.php?edit_aff_campaign_id=$CAMP" "$OUT/c-edit.html" --data-urlencode "token=$T" --data-urlencode "aff_campaign_id=$CAMP" \
  --data-urlencode "aff_network_id=$NET" --data-urlencode "aff_campaign_name=EVAL Campaign A" \
  --data-urlencode "aff_campaign_url=https://offer.example/?sub=[[subid]]" --data-urlencode "aff_campaign_payout=15" --data-urlencode "aff_campaign_cloaking=0"
eq "$(Q "SELECT CONCAT(aff_campaign_payout,'|',aff_campaign_cloaking) FROM 202_aff_campaigns WHERE aff_campaign_id=$CAMP")" "15.00|0" "the edit saved payout and cloaking"
eq "$(Q "SELECT COUNT(*) FROM 202_dirty_hours WHERE aff_campaign_id=$CAMP")" "0" "an edit that keeps the category queues no report re-roll"
Q "INSERT INTO 202_aff_networks (user_id, aff_network_name, aff_network_time) VALUES ($OWNER, 'EVAL Moved Category', UNIX_TIMESTAMP())"
NET2=$(Q "SELECT aff_network_id FROM 202_aff_networks WHERE aff_network_name='EVAL Moved Category'")
get "$SETUP/aff_campaigns.php?edit_aff_campaign_id=$CAMP" "$P"
python3 "$FORM_BODY" "$P" aff_campaign_name "aff_network_id=$NET2" > "$OUT/.body" || bad "the campaign form is on the edit page"
post "$SETUP/aff_campaigns.php?edit_aff_campaign_id=$CAMP" "$OUT/c-move.html" --data-binary "@$OUT/.body"
msgs "$OUT/c-move.html"
eq "$(Q "SELECT aff_network_id FROM 202_aff_campaigns WHERE aff_campaign_id=$CAMP")" "$NET2" "a campaign moved to another category is saved"
eq "$(Q "SELECT CONCAT(ppc_account_id,'|',click_time_from,'|',processed+0) FROM 202_dirty_hours WHERE aff_campaign_id=$CAMP AND user_id=$OWNER")" "0|0|0" \
   "and every click it has up to now is queued for the report rollup"
get "$SETUP/aff_campaigns.php?edit_aff_campaign_id=$CAMP" "$P"
python3 "$FORM_BODY" "$P" aff_campaign_name "aff_network_id=$NET" > "$OUT/.body"
post "$SETUP/aff_campaigns.php?edit_aff_campaign_id=$CAMP" "$OUT/c-move-back.html" --data-binary "@$OUT/.body"
eq "$(Q "SELECT aff_network_id FROM 202_aff_campaigns WHERE aff_campaign_id=$CAMP")" "$NET" "(the campaign is back in its category)"
Q "DELETE FROM 202_dirty_hours WHERE user_id=$OWNER"
Q "DELETE FROM 202_aff_networks WHERE aff_network_id=$NET2"
get "$SETUP/aff_campaigns.php?copy_aff_campaign_id=$CAMP" "$P"; T=$(token_of "$P")
has "$P" 'value="EVAL Campaign A (Copy)"' "copy prefills a named copy"
post "$SETUP/aff_campaigns.php?copy_aff_campaign_id=$CAMP" "$OUT/c-copy.html" --data-urlencode "token=$T" --data-urlencode "aff_campaign_id=$CAMP" \
  --data-urlencode "aff_network_id=$NET" --data-urlencode "aff_campaign_name=Doomed Campaign" \
  --data-urlencode "aff_campaign_url=https://offer.example/b" --data-urlencode "aff_campaign_payout=4" --data-urlencode "aff_campaign_cloaking=0"
eq "$(Q 'SELECT COUNT(*) FROM 202_aff_campaigns WHERE aff_campaign_deleted=0')" "2" "the copy is a second campaign, not an edit"
DCAMP=$(Q "SELECT aff_campaign_id FROM 202_aff_campaigns WHERE aff_campaign_name='Doomed Campaign'")
get "$SETUP/aff_campaigns.php" "$P"; T=$(token_of "$P")
get "$SETUP/aff_campaigns.php?delete_aff_campaign_id=$DCAMP&token=$T" "$OUT/c-del.html"
eq "$(Q "SELECT aff_campaign_deleted FROM 202_aff_campaigns WHERE aff_campaign_id=$DCAMP")" "1" "remove soft-deletes the campaign"

# ─── Landing pages ──────────────────────────────────────────────────────
say "landing pages: simple and advanced"
P="$OUT/landing_pages.html"
get "$SETUP/landing_pages.php" "$P"; T=$(token_of "$P")
for f in token landing_page_id landing_page_type aff_campaign_id landing_page_nickname landing_page_url; do
  form_has "$P" 'id="landing_page_nickname"' "$f" "the landing-page form posts $f"
done
has "$P" "value=\"$CAMP\"" "the campaign list offers the campaign"
post "$SETUP/landing_pages.php" "$OUT/l-bad.html" --data-urlencode "token=$T" --data-urlencode "landing_page_id=" \
  --data-urlencode "landing_page_type=0" --data-urlencode "aff_campaign_id=$CAMP" \
  --data-urlencode "landing_page_nickname=EVAL LP" --data-urlencode "landing_page_url="
field_error "$OUT/l-bad.html" landing_page_url "What is the URL of your landing page?" "a missing URL is refused under its field"
eq "$(Q 'SELECT COUNT(*) FROM 202_landing_pages')" "0" "no landing page written"
post "$SETUP/landing_pages.php" "$OUT/l-add.html" --data-urlencode "token=$T" --data-urlencode "landing_page_id=" \
  --data-urlencode "landing_page_type=0" --data-urlencode "aff_campaign_id=$CAMP" \
  --data-urlencode "landing_page_nickname=EVAL LP" --data-urlencode "landing_page_url=https://lp.example/quiz"
eq "$(Q "SELECT CONCAT(aff_campaign_id,'|',landing_page_type,'|',landing_page_url) FROM 202_landing_pages WHERE landing_page_nickname='EVAL LP'")" \
   "$CAMP|0|https://lp.example/quiz" "the simple landing page was written under its campaign"
LP=$(Q "SELECT landing_page_id FROM 202_landing_pages WHERE landing_page_nickname='EVAL LP'")
post "$SETUP/landing_pages.php" "$OUT/l-adv.html" --data-urlencode "token=$T" --data-urlencode "landing_page_id=" \
  --data-urlencode "landing_page_type=1" --data-urlencode "aff_campaign_id=" \
  --data-urlencode "landing_page_nickname=EVAL Advanced LP" --data-urlencode "landing_page_url=https://lp.example/adv"
ALP=$(Q "SELECT landing_page_id FROM 202_landing_pages WHERE landing_page_nickname='EVAL Advanced LP' AND landing_page_type=1")
eq "$([ -n "$ALP" ] && echo yes)" "yes" "the advanced landing page was written"
get "$SETUP/landing_pages.php?edit_landing_page_id=$LP" "$P"; T=$(token_of "$P")
has "$P" 'value="EVAL LP"' "the edit form is filled"
post "$SETUP/landing_pages.php?edit_landing_page_id=$LP" "$OUT/l-edit.html" --data-urlencode "token=$T" --data-urlencode "landing_page_id=$LP" \
  --data-urlencode "landing_page_type=0" --data-urlencode "aff_campaign_id=$CAMP" \
  --data-urlencode "landing_page_nickname=EVAL LP Renamed" --data-urlencode "landing_page_url=https://lp.example/quiz?v=2"
eq "$(Q "SELECT landing_page_nickname FROM 202_landing_pages WHERE landing_page_id=$LP")" "EVAL LP Renamed" "the edit saved to the same row"
post "$SETUP/landing_pages.php" "$OUT/l-add3.html" --data-urlencode "token=$T" --data-urlencode "landing_page_id=" \
  --data-urlencode "landing_page_type=0" --data-urlencode "aff_campaign_id=$CAMP" \
  --data-urlencode "landing_page_nickname=Doomed LP" --data-urlencode "landing_page_url=https://lp.example/doomed"
DLP=$(Q "SELECT landing_page_id FROM 202_landing_pages WHERE landing_page_nickname='Doomed LP'")
get "$SETUP/landing_pages.php" "$P"; T=$(token_of "$P")
get "$SETUP/landing_pages.php?delete_landing_page_id=$DLP&delete_landing_page_name=Doomed&delete_landing_page_type=0&token=$T" "$OUT/l-del.html"
eq "$(Q "SELECT landing_page_deleted FROM 202_landing_pages WHERE landing_page_id=$DLP")" "1" "remove soft-deletes the landing page"

# ─── Text ads ───────────────────────────────────────────────────────────
say "text ads"
P="$OUT/text_ads.html"
get "$SETUP/text_ads.php" "$P"; T=$(token_of "$P")
for f in token text_ad_id text_ad_type aff_campaign_id landing_page_id text_ad_name text_ad_headline text_ad_description text_ad_display_url; do
  form_has "$P" 'id="text_ad_name"' "$f" "the text-ad form posts $f"
done
post "$SETUP/text_ads.php" "$OUT/t-bad.html" --data-urlencode "token=$T" --data-urlencode "text_ad_id=" --data-urlencode "text_ad_type=0" \
  --data-urlencode "aff_campaign_id=$CAMP" --data-urlencode "landing_page_id=0" --data-urlencode "text_ad_name=EVAL Ad" \
  --data-urlencode "text_ad_headline=" --data-urlencode "text_ad_description=Save big" --data-urlencode "text_ad_display_url=example.com"
field_error "$OUT/t-bad.html" text_ad_headline "What is your ad headline?" "a missing headline is refused under its field"
eq "$(Q 'SELECT COUNT(*) FROM 202_text_ads')" "0" "no ad written"
post "$SETUP/text_ads.php" "$OUT/t-add.html" --data-urlencode "token=$T" --data-urlencode "text_ad_id=" --data-urlencode "text_ad_type=0" \
  --data-urlencode "aff_campaign_id=$CAMP" --data-urlencode "landing_page_id=0" --data-urlencode "text_ad_name=EVAL Ad" \
  --data-urlencode "text_ad_headline=Cruise to Mars" --data-urlencode "text_ad_description=Save big" --data-urlencode "text_ad_display_url=example.com"
eq "$(Q "SELECT CONCAT(aff_campaign_id,'|',text_ad_type,'|',text_ad_headline) FROM 202_text_ads WHERE text_ad_name='EVAL Ad'")" "$CAMP|0|Cruise to Mars" "the text ad was written under its campaign"
AD=$(Q "SELECT text_ad_id FROM 202_text_ads WHERE text_ad_name='EVAL Ad'")
post "$SETUP/text_ads.php" "$OUT/t-adv.html" --data-urlencode "token=$T" --data-urlencode "text_ad_id=" --data-urlencode "text_ad_type=1" \
  --data-urlencode "aff_campaign_id=" --data-urlencode "landing_page_id=$ALP" --data-urlencode "text_ad_name=EVAL Adv Ad" \
  --data-urlencode "text_ad_headline=Pick one" --data-urlencode "text_ad_description=Several offers" --data-urlencode "text_ad_display_url=example.com/adv"
eq "$(Q "SELECT CONCAT(landing_page_id,'|',text_ad_type) FROM 202_text_ads WHERE text_ad_name='EVAL Adv Ad'")" "$ALP|1" "the advanced-LP ad was written under its landing page"
get "$SETUP/text_ads.php?edit_text_ad_id=$AD" "$P"; T=$(token_of "$P")
post "$SETUP/text_ads.php?edit_text_ad_id=$AD" "$OUT/t-edit.html" --data-urlencode "token=$T" --data-urlencode "text_ad_id=$AD" --data-urlencode "text_ad_type=0" \
  --data-urlencode "aff_campaign_id=$CAMP" --data-urlencode "landing_page_id=0" --data-urlencode "text_ad_name=EVAL Ad" \
  --data-urlencode "text_ad_headline=Cruise to Mars, now" --data-urlencode "text_ad_description=Save big" --data-urlencode "text_ad_display_url=example.com"
eq "$(Q "SELECT text_ad_headline FROM 202_text_ads WHERE text_ad_id=$AD")" "Cruise to Mars, now" "the edit saved to the same row"
get "$SETUP/text_ads.php" "$P"; T=$(token_of "$P")
DAD=$(Q "SELECT text_ad_id FROM 202_text_ads WHERE text_ad_name='EVAL Adv Ad'")
get "$SETUP/text_ads.php?delete_text_ad_id=$DAD&delete_text_ad_name=x&token=$T" "$OUT/t-del.html"
eq "$(Q "SELECT text_ad_deleted FROM 202_text_ads WHERE text_ad_id=$DAD")" "1" "remove soft-deletes the ad"

# ─── Rotators ───────────────────────────────────────────────────────────
say "rotators: a redirector with a rule"
P="$OUT/rotator.html"
get "$SETUP/rotator.php" "$P"; T=$(token_of "$P")
form_has "$P" 'id="rotator_name"' token "the redirector form carries the token"
post "$SETUP/rotator.php" "$OUT/r-empty.html" --data-urlencode "token=$T" --data-urlencode "rotator_name="
field_error "$OUT/r-empty.html" rotator_name "Type in the name of your rotator!" "an empty name is refused under its field"
eq "$(Q 'SELECT COUNT(*) FROM 202_rotators')" "0" "no redirector written"
post "$SETUP/rotator.php" "$OUT/r-add.html" --data-urlencode "token=$T" --data-urlencode "rotator_name=EVAL Redirector"
ROT=$(Q "SELECT id FROM 202_rotators WHERE name='EVAL Redirector' AND user_id=$OWNER")
eq "$([ -n "$ROT" ] && echo yes)" "yes" "the redirector was written"
get "$SETUP/rotator.php?rotator_id=$ROT" "$P"; T=$(token_of "$P")
has "$P" 'data-rule-id="none"' "choosing it opens the rules editor with a first, empty rule"
RULE_ARGS=(--data-urlencode "post_rules=1" --data-urlencode "rotator_id=$ROT" --data-urlencode "default_type=campaign" --data-urlencode "defaults=$CAMP"
  --data-urlencode "data[0][rule_id]=none" --data-urlencode "data[0][rule_name]=US mobile" --data-urlencode "data[0][status]=active" --data-urlencode "data[0][split]=false"
  --data-urlencode "data[0][redirects][0][id]=none" --data-urlencode "data[0][redirects][0][type]=url" --data-urlencode "data[0][redirects][0][value]=https://mobile.example/"
  --data-urlencode "data[0][criteria][0][criteria_id]=none" --data-urlencode "data[0][criteria][0][type]=country" --data-urlencode "data[0][criteria][0][statement]=is" --data-urlencode "data[0][criteria][0][value]=United States(US),United Kingdom(GB)")
ajax "$AJAX/rotator.php" "$OUT/r-csrf.txt" --data-urlencode "token=wrong" "${RULE_ARGS[@]}"
has "$OUT/r-csrf.txt" "ERROR" "saving rules with a bad token is refused"
eq "$(Q "SELECT COUNT(*) FROM 202_rotator_rules WHERE rotator_id=$ROT")" "0" "and writes no rule"
# The redirects read a rule with no criterion as every visitor: the save
# refuses one, as the API's rule writes do, with nothing else in the answer.
NO_CRITERION=(--data-urlencode "post_rules=1" --data-urlencode "rotator_id=$ROT" --data-urlencode "default_type=campaign" --data-urlencode "defaults=$CAMP"
  --data-urlencode "data[0][rule_id]=none" --data-urlencode "data[0][rule_name]=Everyone" --data-urlencode "data[0][status]=active" --data-urlencode "data[0][split]=false"
  --data-urlencode "data[0][redirects][0][id]=none" --data-urlencode "data[0][redirects][0][type]=url" --data-urlencode "data[0][redirects][0][value]=https://everyone.example/")
ajax "$AJAX/rotator.php" "$OUT/r-nocrit.txt" --data-urlencode "token=$T" "${NO_CRITERION[@]}"
eq "$(cat "$OUT/r-nocrit.txt")" "ERROR" "a rule with no criterion is refused"
ajax "$AJAX/rotator.php" "$OUT/r-novalue.txt" --data-urlencode "token=$T" "${NO_CRITERION[@]}" \
  --data-urlencode "data[0][criteria][0][criteria_id]=none" --data-urlencode "data[0][criteria][0][type]=country" --data-urlencode "data[0][criteria][0][statement]=is" --data-urlencode "data[0][criteria][0][value]="
eq "$(cat "$OUT/r-novalue.txt")" "ERROR" "so is one whose criterion has no value"
eq "$(Q "SELECT COUNT(*) FROM 202_rotator_rules WHERE rotator_id=$ROT")" "0" "and neither writes a rule"
ajax "$AJAX/rotator.php" "$OUT/r-rules.txt" --data-urlencode "token=$T" "${RULE_ARGS[@]}"
has "$OUT/r-rules.txt" "DONE" "saving rules with the token is accepted"
eq "$(Q "SELECT default_campaign FROM 202_rotators WHERE id=$ROT")" "$CAMP" "the default campaign was stored"
eq "$(Q "SELECT CONCAT(rule_name,'|',status,'|',splittest) FROM 202_rotator_rules WHERE rotator_id=$ROT")" "US mobile|1|0" "the rule was stored"
eq "$(Q "SELECT CONCAT(type,'|',statement,'|',value) FROM 202_rotator_rules_criteria WHERE rotator_id=$ROT")" "country|is|United States(US),United Kingdom(GB)" "its criterion was stored"
RULE=$(Q "SELECT id FROM 202_rotator_rules WHERE rotator_id=$ROT")
eq "$(Q "SELECT redirect_url FROM 202_rotator_rules_redirects WHERE rule_id=$RULE")" "https://mobile.example/" "its redirect was stored"
get "$SETUP/rotator.php?rotator_id=$ROT" "$P"
has "$P" "data-rule-id=\"$RULE\"" "the editor reloads the saved rule"
has "$P" 'value="United States(US),United Kingdom(GB)"' "with its criterion's values"
has "$P" 'value="https://mobile.example/"' "and its redirect"

# An advanced landing page belongs to no campaign (aff_campaign_id 0). The
# destination list inner-joined the campaigns, so it offered none of them: a
# rule already pointing at one rendered its select with nothing chosen, and
# the next save repointed it (#164, #173).
say "rotators: a rule and a default on an advanced landing page"
ADV_ARGS=(--data-urlencode "post_rules=1" --data-urlencode "rotator_id=$ROT" --data-urlencode "default_type=lp" --data-urlencode "defaults=$ALP"
  --data-urlencode "data[0][rule_id]=$RULE" --data-urlencode "data[0][rule_name]=US mobile" --data-urlencode "data[0][status]=active" --data-urlencode "data[0][split]=false"
  --data-urlencode "data[0][redirects][0][id]=none" --data-urlencode "data[0][redirects][0][type]=lp" --data-urlencode "data[0][redirects][0][value]=$ALP"
  --data-urlencode "data[0][criteria][0][criteria_id]=$(Q "SELECT id FROM 202_rotator_rules_criteria WHERE rotator_id=$ROT")" --data-urlencode "data[0][criteria][0][type]=country" --data-urlencode "data[0][criteria][0][statement]=is" --data-urlencode "data[0][criteria][0][value]=United States(US),United Kingdom(GB)")
get "$SETUP/rotator.php?rotator_id=$ROT" "$P"; T=$(token_of "$P")
ajax "$AJAX/rotator.php" "$OUT/r-adv.txt" --data-urlencode "token=$T" "${ADV_ARGS[@]}"
has "$OUT/r-adv.txt" "DONE" "a rule and a default on the advanced landing page are accepted"
eq "$(Q "SELECT CONCAT(IFNULL(default_lp,''),'|',IFNULL(default_campaign,'')) FROM 202_rotators WHERE id=$ROT")" "$ALP|" "the default is the advanced landing page"
eq "$(Q "SELECT redirect_lp FROM 202_rotator_rules_redirects WHERE rule_id=$RULE")" "$ALP" "and so is the rule's redirect"
get "$SETUP/rotator.php?rotator_id=$ROT" "$P"
selected_lp() { # file select-marker label
  if python3 - "$1" "$2" "$ALP" <<'PY'
import re, sys
html = open(sys.argv[1], encoding='utf-8', errors='replace').read()
# The editor's blank rows live in <template>s; the saved rule is outside them.
html = re.sub(r'<template\b.*?</template>', '', html, flags=re.S)
marker, lp = sys.argv[2], sys.argv[3]
found = 0
for m in re.finditer(r'<select\b[^>]*' + marker + r'[^>]*>(.*?)</select>', html, re.S):
    found += 1
    chosen = re.findall(r'<option value="([^"]*)"[^>]*\bselected\b', m.group(1))
    if chosen != [lp]:
        sys.exit(2)
sys.exit(0 if found else 1)
PY
  then ok "$3"; else bad "$3"; fi
}
selected_lp "$P" 'name="default_lp"' "the default's select shows the advanced landing page chosen"
selected_lp "$P" 'data-rule-field="redirect_lp"' "the rule's redirect select shows it chosen"
has "$P" "(advanced)" "and names it as an advanced page"

# A rule an older API call stored with no criterion is listed as what the
# redirects read it as, so it can be found.
say "rotators: a stored rule with no criterion is listed as matching any visitor"
mysql_q "$DB" -e "INSERT INTO 202_rotators SET user_id=$OWNER, public_id=990001, name='EVAL Legacy Redirector', default_url='https://d.example/';
  INSERT INTO 202_rotator_rules SET rotator_id=LAST_INSERT_ID(), rule_name='EVAL Legacy Rule', splittest=0, status=1;"
LEGACY_ROT=$(Q "SELECT id FROM 202_rotators WHERE name='EVAL Legacy Redirector'")
get "$SETUP/rotator.php" "$OUT/r-legacy.html"
has "$OUT/r-legacy.html" "If any visitor (no criteria)" "the list says the rule matches any visitor"
mysql_q "$DB" -e "DELETE FROM 202_rotator_rules WHERE rotator_id=$LEGACY_ROT; DELETE FROM 202_rotators WHERE id=$LEGACY_ROT;"
# A criterion typed as "all" is stored as ALL, the spelling every reader
# shares (Prosper202\Rotator\Criterion): offrtr.php read only ALL as every
# visitor, so a rule saved as "all" sent offer-link clicks to the default.
say "rotators: a criterion typed as all is stored as ALL and listed as any visitor"
ALL_ARGS=("${ADV_ARGS[@]/%value]=United States(US),United Kingdom(GB)/value]=all}")
get "$SETUP/rotator.php?rotator_id=$ROT" "$P"; T=$(token_of "$P")
ajax "$AJAX/rotator.php" "$OUT/r-all.txt" --data-urlencode "token=$T" "${ALL_ARGS[@]}"
has "$OUT/r-all.txt" "DONE" "a rule whose criterion is all is accepted"
eq "$(Q "SELECT value FROM 202_rotator_rules_criteria WHERE rotator_id=$ROT")" "ALL" "and its criterion is stored as ALL"
get "$SETUP/rotator.php" "$OUT/r-all-list.html"
has "$OUT/r-all-list.html" "If any visitor" "the list says the rule matches any visitor"
# ALL matches every visitor whatever the type: an IP criterion of ALL was
# refused as "not an IP address".
IP_ALL_ARGS=()
for arg in "${ALL_ARGS[@]}"; do
  [ "$arg" = "data[0][criteria][0][type]=country" ] && arg="data[0][criteria][0][type]=ip"
  IP_ALL_ARGS+=("$arg")
done
ajax "$AJAX/rotator.php" "$OUT/r-ip-all.txt" --data-urlencode "token=$T" "${IP_ALL_ARGS[@]}"
has "$OUT/r-ip-all.txt" "DONE" "an IP criterion of all is accepted"
eq "$(Q "SELECT CONCAT(type,'|',value) FROM 202_rotator_rules_criteria WHERE rotator_id=$ROT")" "ip|ALL" "and stored as ALL"

# ─── Trackers ───────────────────────────────────────────────────────────
say "trackers: generate, list, delete"
P="$OUT/get_trackers.html"
get "$SETUP/get_trackers.php" "$P"; T=$(token_of "$P")
for f in tracker_type aff_network_id aff_campaign_id method_of_promotion landing_page_id text_ad_id click_cloaking tracker_rotator ppc_network_id ppc_account_id cost_type cpc_dollars cpc_cents cpa_dollars cpa_cents t202kw t202b t202ref c1 c2 c3 c4; do
  form_has "$P" 'id="tracking_form"' "$f" "the tracker form posts $f"
done
ajax "$AJAX/generate_tracking_link.php" "$OUT/k-csrf.html" --data-urlencode "token=wrong" --data-urlencode "tracker_type=0"
eq "$LAST_CODE" "403" "generating without the token is refused"
eq "$(Q 'SELECT COUNT(*) FROM 202_trackers')" "0" "and writes nothing"
# The click path reads a cloaking value the form never offers as the campaign's.
ajax "$AJAX/generate_tracking_link.php" "$OUT/k-cloak.html" --data-urlencode "token=$T" --data-urlencode "tracker_type=0" \
  --data-urlencode "aff_network_id=$NET" --data-urlencode "aff_campaign_id=$CAMP" --data-urlencode "method_of_promotion=directlink" \
  --data-urlencode "click_cloaking=2" --data-urlencode "cost_type=cpc" --data-urlencode "cpc_dollars=0" --data-urlencode "cpc_cents=25"
has "$OUT/k-cloak.html" "Choose the cloaking for this link: as the campaign sets it, off, or on." "a cloaking value the form never offers is refused in words"
eq "$(Q 'SELECT COUNT(*) FROM 202_trackers')" "0" "and writes nothing"
ajax "$AJAX/generate_tracking_link.php" "$OUT/k-dl.html" --data-urlencode "token=$T" --data-urlencode "tracker_type=0" \
  --data-urlencode "aff_network_id=$NET" --data-urlencode "aff_campaign_id=$CAMP" --data-urlencode "method_of_promotion=directlink" \
  --data-urlencode "landing_page_id=0" --data-urlencode "text_ad_id=$AD" --data-urlencode "click_cloaking=-1" \
  --data-urlencode "ppc_network_id=$SRC" --data-urlencode "ppc_account_id=$ACC" --data-urlencode "cost_type=cpc" \
  --data-urlencode "cpc_dollars=0" --data-urlencode "cpc_cents=25" --data-urlencode "c1=spring"
has "$OUT/k-dl.html" "tracking202/redirect/dl.php?t202id=" "a direct-link tracker answers with its dl.php link"
has "$OUT/k-dl.html" "c1=spring" "carrying c1"
has "$OUT/k-dl.html" "p202-code" "in the v2 code box"
eq "$(Q "SELECT CONCAT(aff_campaign_id,'|',text_ad_id,'|',ppc_account_id,'|',click_cpc,'|',landing_page_id) FROM 202_trackers")" "$CAMP|$AD|$ACC|0.25000|0" "the tracker row holds what was posted"
ajax "$AJAX/generate_tracking_link.php" "$OUT/k-lp.html" --data-urlencode "token=$T" --data-urlencode "tracker_type=0" \
  --data-urlencode "aff_network_id=$NET" --data-urlencode "aff_campaign_id=$CAMP" --data-urlencode "method_of_promotion=landingpage" \
  --data-urlencode "landing_page_id=$LP" --data-urlencode "click_cloaking=0" --data-urlencode "cost_type=cpa" --data-urlencode "cpa_dollars=3" --data-urlencode "cpa_cents=00"
has "$OUT/k-lp.html" "lp.example/quiz" "a landing-page tracker answers with the landing page URL"
hasnt "$OUT/k-lp.html" "not attached to any cloaking preference" "cloaking off for the link is a preference, not a missing one"
ajax "$AJAX/generate_tracking_link.php" "$OUT/k-lpmissing.html" --data-urlencode "token=$T" --data-urlencode "tracker_type=0" \
  --data-urlencode "aff_network_id=$NET" --data-urlencode "aff_campaign_id=$CAMP" --data-urlencode "method_of_promotion=landingpage" --data-urlencode "landing_page_id=0"
has "$OUT/k-lpmissing.html" "You have not selected a landing page to use." "a landing-page tracker with no page is refused in words"
ajax "$AJAX/generate_tracking_link.php" "$OUT/k-rtr.html" --data-urlencode "token=$T" --data-urlencode "tracker_type=2" \
  --data-urlencode "tracker_rotator=$ROT" --data-urlencode "cost_type=cpc" --data-urlencode "cpc_dollars=0" --data-urlencode "cpc_cents=10"
has "$OUT/k-rtr.html" "tracking202/redirect/rtr.php?t202id=" "a redirector tracker answers with its rtr.php link"
eq "$(Q 'SELECT COUNT(*) FROM 202_trackers')" "3" "three trackers stored"
eq "$(Q "SELECT click_cloaking FROM 202_trackers WHERE rotator_id=$ROT")" "-1" "a link posted with no cloaking leaves it to the campaign"
get "$SETUP/get_trackers.php" "$P"; T=$(token_of "$P")
KID=$(Q "SELECT tracker_id FROM 202_trackers WHERE rotator_id=$ROT")
has "$P" "data-tracker-id=\"$KID\"" "the list shows the redirector tracker"

say "trackers: the list's links carry the traffic source's live variables only"
# Removing a variable in the variables dialog marks it deleted; the list read
# every variable the source ever had, so the removed one stayed on its links.
KWVAR=$(Q "SELECT ppc_variable_id FROM 202_ppc_network_variables WHERE ppc_network_id=$SRC AND parameter='kw' AND deleted=0")
ajax "$AJAX/custom_variables.php" "$OUT/v-two.txt" --data-urlencode "token=$T" --data-urlencode "post_vars=1" --data-urlencode "ppc_network_id=$SRC" \
  --data-urlencode "vars[0][id]=$KWVAR" --data-urlencode "vars[0][name]=Keyword" --data-urlencode "vars[0][parameter]=kw" --data-urlencode "vars[0][placeholder]={keyword}" \
  --data-urlencode "vars[1][id]=false" --data-urlencode "vars[1][name]=Gone" --data-urlencode "vars[1][parameter]=gonevar" --data-urlencode "vars[1][placeholder]={gone}"
has "$OUT/v-two.txt" "DONE" "a second variable is saved"
get "$SETUP/get_trackers.php" "$P"; T=$(token_of "$P")
has "$P" "kw={keyword}&amp;gonevar={gone}" "the direct link carries both, in the order they were added"
ajax "$AJAX/custom_variables.php" "$OUT/v-one.txt" --data-urlencode "token=$T" --data-urlencode "post_vars=1" --data-urlencode "ppc_network_id=$SRC" \
  --data-urlencode "vars[0][id]=$KWVAR" --data-urlencode "vars[0][name]=Keyword" --data-urlencode "vars[0][parameter]=kw" --data-urlencode "vars[0][placeholder]={keyword}"
eq "$(Q "SELECT deleted FROM 202_ppc_network_variables WHERE ppc_network_id=$SRC AND parameter='gonevar'")" "1" "saving the dialog without it removes it"
get "$SETUP/get_trackers.php" "$P"; T=$(token_of "$P")
has "$P" "kw={keyword}" "the list's link still carries the live variable"
hasnt "$P" "gonevar=" "and no longer the removed one"
ajax "$AJAX/delete_tracker.php" "$OUT/k-del-csrf.txt" --data-urlencode "tracker_id=$KID"
eq "$LAST_CODE" "403" "deleting a tracker without the token is answered 403"
eq "$(Q "SELECT COUNT(*) FROM 202_trackers WHERE tracker_id=$KID")" "1" "and deletes nothing"
# A delete that does not happen must not answer like one that did: the list
# removes the row on a 200 (#173). Planted with a trigger that refuses it.
mysql_q --delimiter='//' "$DB" -e "DROP TRIGGER IF EXISTS rv3_fail_tracker_delete// CREATE TRIGGER rv3_fail_tracker_delete BEFORE DELETE ON 202_trackers FOR EACH ROW BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'planted by setup-pages.sh'; END//" || bad "the planted delete failure could not be created"
ajax "$AJAX/delete_tracker.php" "$OUT/k-del-fail.txt" --data-urlencode "token=$T" --data-urlencode "tracker_id=$KID"
mysql_q "$DB" -e "DROP TRIGGER IF EXISTS rv3_fail_tracker_delete"
eq "$LAST_CODE" "500" "a tracker delete that fails is answered 500"
has "$OUT/k-del-fail.txt" "The tracker could not be deleted." "in words"
eq "$(Q "SELECT COUNT(*) FROM 202_trackers WHERE tracker_id=$KID")" "1" "and the tracker is still there"
ajax "$AJAX/delete_tracker.php" "$OUT/k-del.txt" --data-urlencode "token=$T" --data-urlencode "tracker_id=$KID"
eq "$(Q "SELECT COUNT(*) FROM 202_trackers WHERE tracker_id=$KID")" "0" "deleting with the token removes it"
PUB=$(Q "SELECT tracker_id_public FROM 202_trackers WHERE landing_page_id=$LP")
get "$SETUP/get_trackers.php?edit_tracker_id=$PUB" "$P"
has "$P" 'name="edit_tracker"' "editing a tracker carries edit_tracker"
has "$P" "value=\"$PUB\"" "and its public id"

# ─── Landing-page code ──────────────────────────────────────────────────
say "landing-page code"
get "$SETUP/get_simple_landing_code.php" "$P"; T=$(token_of "$P")
for f in aff_network_id aff_campaign_id method_of_promotion landing_page_id; do
  form_has "$P" 'id="tracking_form"' "$f" "the simple code form posts $f"
done
ajax "$AJAX/get_landing_code.php" "$OUT/lc.html" --data-urlencode "token=$T" --data-urlencode "aff_network_id=$NET" \
  --data-urlencode "aff_campaign_id=$CAMP" --data-urlencode "method_of_promotion=landingpage" --data-urlencode "landing_page_id=$LP"
has "$OUT/lc.html" "redirect/go.php?lpip=" "the simple code answers with the outbound link"
has "$OUT/lc.html" "p202-code" "in the v2 code box"
ajax "$AJAX/get_landing_code.php" "$OUT/lc-bad.html" --data-urlencode "token=$T" --data-urlencode "aff_network_id=$NET" \
  --data-urlencode "aff_campaign_id=$CAMP" --data-urlencode "method_of_promotion=landingpage" --data-urlencode "landing_page_id=0"
has "$OUT/lc-bad.html" "You have not selected a landing page to use." "no landing page is refused in words"
get "$SETUP/get_adv_landing_code.php" "$P"; T=$(token_of "$P")
for f in landing_page_id counter offer_type1 aff_campaign_id_1 rotator_id_1; do
  form_has "$P" 'id="tracking_form"' "$f" "the advanced code form posts $f"
done
ajax "$AJAX/get_adv_landing_code.php" "$OUT/alc.html" --data-urlencode "token=$T" --data-urlencode "landing_page_id=$ALP" --data-urlencode "counter=1" \
  --data-urlencode "offer_type1=campaign" --data-urlencode "aff_campaign_id_1=$CAMP" --data-urlencode "rotator_id_1=0" \
  --data-urlencode "offer_type2=rotator" --data-urlencode "aff_campaign_id_2=0" --data-urlencode "rotator_id_2=$ROT"
has "$OUT/alc.html" "redirect/go.php?acip=" "the advanced code answers with the campaign offer's outbound link"
has "$OUT/alc.html" "redirect/go.php?rpi=" "and the redirector offer's"
has "$OUT/alc.html" "p202-code" "in the v2 code box"
ajax "$AJAX/get_adv_landing_code.php" "$OUT/alc-bad.html" --data-urlencode "token=$T" --data-urlencode "landing_page_id=$ALP" --data-urlencode "counter=0" \
  --data-urlencode "offer_type1=campaign" --data-urlencode "aff_campaign_id_1=0" --data-urlencode "rotator_id_1=0"
has "$OUT/alc-bad.html" "Please select a campaign or rotator" "no offer is refused in words"

# ─── Another account's ids ──────────────────────────────────────────────
# Rows another account owns, written straight to the tables. Every endpoint
# that takes an id must refuse these by name and write nothing: the tracker
# generator and the redirector's rule save took them as posted (#164, #173).
say "another account's ids are refused"
FOREIGN=$((OWNER + 1000))
NOW=$(date +%s)
Q "INSERT INTO 202_aff_networks (user_id, aff_network_name, aff_network_time) VALUES ($FOREIGN, 'Foreign Network', $NOW)"
FNET=$(Q "SELECT aff_network_id FROM 202_aff_networks WHERE user_id=$FOREIGN")
Q "INSERT INTO 202_aff_campaigns (user_id, aff_network_id, aff_campaign_id_public, aff_campaign_name, aff_campaign_url, aff_campaign_payout, aff_campaign_time, aff_campaign_foreign_payout) VALUES ($FOREIGN, $FNET, 99001, 'Foreign Secret Campaign', 'https://foreign.example/', 1.00, $NOW, 0)"
FCAMP=$(Q "SELECT aff_campaign_id FROM 202_aff_campaigns WHERE user_id=$FOREIGN")
Q "INSERT INTO 202_landing_pages (user_id, aff_campaign_id, landing_page_id_public, landing_page_nickname, landing_page_url, landing_page_type, landing_page_time) VALUES ($FOREIGN, 0, 99002, 'Foreign LP', 'https://foreign.example/lp', 1, $NOW)"
FLP=$(Q "SELECT landing_page_id FROM 202_landing_pages WHERE user_id=$FOREIGN")
Q "INSERT INTO 202_text_ads (user_id, aff_campaign_id, landing_page_id, text_ad_name, text_ad_headline, text_ad_description, text_ad_display_url, text_ad_time) VALUES ($FOREIGN, $FCAMP, 0, 'Foreign Ad', 'h', 'd', 'u', $NOW)"
FAD=$(Q "SELECT text_ad_id FROM 202_text_ads WHERE user_id=$FOREIGN")
Q "INSERT INTO 202_ppc_networks (user_id, ppc_network_name, ppc_network_time) VALUES ($FOREIGN, 'Foreign Source', $NOW)"
FSRC=$(Q "SELECT ppc_network_id FROM 202_ppc_networks WHERE user_id=$FOREIGN")
Q "INSERT INTO 202_ppc_accounts (user_id, ppc_network_id, ppc_account_name, ppc_account_time) VALUES ($FOREIGN, $FSRC, 'Foreign Account', $NOW)"
FACC=$(Q "SELECT ppc_account_id FROM 202_ppc_accounts WHERE user_id=$FOREIGN")
Q "INSERT INTO 202_rotators (public_id, user_id, name) VALUES (99003, $FOREIGN, 'Foreign Redirector')"
FROT=$(Q "SELECT id FROM 202_rotators WHERE user_id=$FOREIGN")
Q "INSERT INTO 202_rotator_rules (rotator_id, rule_name) VALUES ($FROT, 'Foreign Rule')"
FRULE=$(Q "SELECT id FROM 202_rotator_rules WHERE rotator_id=$FROT")
Q "INSERT INTO 202_rotator_rules_criteria (rotator_id, rule_id, type, statement, value) VALUES ($FROT, $FRULE, 'country', 'is', 'FR')"
FCRIT=$(Q "SELECT id FROM 202_rotator_rules_criteria WHERE rotator_id=$FROT")
Q "INSERT INTO 202_rotator_rules_redirects (rule_id, redirect_url, name) VALUES ($FRULE, 'https://foreign.example/r', 'Foreign')"
FRED=$(Q "SELECT id FROM 202_rotator_rules_redirects WHERE rule_id=$FRULE")
eq "$([ -n "$FCAMP" ] && [ -n "$FLP" ] && [ -n "$FAD" ] && [ -n "$FACC" ] && [ -n "$FRED" ] && [ -n "$FCRIT" ] && echo yes)" "yes" "the other account's rows are in place"

get "$SETUP/get_trackers.php" "$P"; T=$(token_of "$P")
TRACKERS=$(Q 'SELECT COUNT(*) FROM 202_trackers')
foreign_link() { # label expected-sentence args...
  local label="$1" sentence="$2"; shift 2
  ajax "$AJAX/generate_tracking_link.php" "$OUT/k-foreign.html" --data-urlencode "token=$T" "$@"
  has "$OUT/k-foreign.html" "$sentence" "a tracker naming another account's $label is refused by name"
  hasnt "$OUT/k-foreign.html" "t202id=" "and answers with no link"
  hasnt "$OUT/k-foreign.html" "Foreign" "or any of its names"
}
DL=(--data-urlencode "tracker_type=0" --data-urlencode "method_of_promotion=directlink" --data-urlencode "landing_page_id=0" --data-urlencode "click_cloaking=-1" --data-urlencode "cost_type=cpc" --data-urlencode "cpc_dollars=0" --data-urlencode "cpc_cents=10")
foreign_link "campaign" "That campaign is not one of yours" "${DL[@]}" --data-urlencode "aff_network_id=$NET" --data-urlencode "aff_campaign_id=$FCAMP"
foreign_link "category" "That campaign category is not one of yours" "${DL[@]}" --data-urlencode "aff_network_id=$FNET" --data-urlencode "aff_campaign_id=$CAMP"
foreign_link "text ad" "That text ad is not one of yours" "${DL[@]}" --data-urlencode "aff_network_id=$NET" --data-urlencode "aff_campaign_id=$CAMP" --data-urlencode "text_ad_id=$FAD"
foreign_link "traffic source account" "That traffic source account is not one of yours" "${DL[@]}" --data-urlencode "aff_network_id=$NET" --data-urlencode "aff_campaign_id=$CAMP" --data-urlencode "ppc_network_id=$SRC" --data-urlencode "ppc_account_id=$FACC"
foreign_link "traffic source" "That traffic source is not one of yours" "${DL[@]}" --data-urlencode "aff_network_id=$NET" --data-urlencode "aff_campaign_id=$CAMP" --data-urlencode "ppc_network_id=$FSRC" --data-urlencode "ppc_account_id=$ACC"
foreign_link "landing page" "That landing page is not one of yours" --data-urlencode "tracker_type=1" --data-urlencode "landing_page_id=$FLP" --data-urlencode "click_cloaking=-1" --data-urlencode "cost_type=cpc" --data-urlencode "cpc_dollars=0" --data-urlencode "cpc_cents=10"
foreign_link "redirector" "That redirector is not one of yours" --data-urlencode "tracker_type=2" --data-urlencode "tracker_rotator=$FROT" --data-urlencode "cost_type=cpc" --data-urlencode "cpc_dollars=0" --data-urlencode "cpc_cents=10"
eq "$(Q 'SELECT COUNT(*) FROM 202_trackers')" "$TRACKERS" "none of those wrote a tracker"
eq "$(Q "SELECT COUNT(*) FROM 202_trackers WHERE aff_campaign_id=$FCAMP OR rotator_id=$FROT OR text_ad_id=$FAD OR ppc_account_id=$FACC OR landing_page_id=$FLP")" "0" "and nothing anywhere points at the other account's rows"
# The same request with this account's own ids still makes a link, so the
# refusals above are about ownership, not about the shape of the request.
ajax "$AJAX/generate_tracking_link.php" "$OUT/k-own.html" --data-urlencode "token=$T" "${DL[@]}" --data-urlencode "aff_network_id=$NET" --data-urlencode "aff_campaign_id=$CAMP" --data-urlencode "ppc_network_id=$SRC" --data-urlencode "ppc_account_id=$ACC" --data-urlencode "text_ad_id=$AD"
has "$OUT/k-own.html" "tracking202/redirect/dl.php?t202id=" "the same request with this account's ids makes its link"

get "$SETUP/rotator.php?rotator_id=$ROT" "$P"; T=$(token_of "$P")
BEFORE_R=$(Q "SELECT CONCAT(IFNULL(default_lp,''),'|',IFNULL(default_campaign,'')) FROM 202_rotators WHERE id=$ROT")
foreign_rules() { # label args...
  local label="$1"; shift
  ajax "$AJAX/rotator.php" "$OUT/r-foreign.txt" --data-urlencode "token=$T" --data-urlencode "post_rules=1" --data-urlencode "rotator_id=$ROT" "$@"
  has "$OUT/r-foreign.txt" "ERROR" "saving rules that name another account's $label is refused"
}
RULE_OK=(--data-urlencode "data[0][rule_name]=US mobile" --data-urlencode "data[0][status]=active" --data-urlencode "data[0][split]=false"
  --data-urlencode "data[0][criteria][0][type]=country" --data-urlencode "data[0][criteria][0][statement]=is" --data-urlencode "data[0][criteria][0][value]=United States(US),United Kingdom(GB)")
foreign_rules "campaign as the default" --data-urlencode "default_type=campaign" --data-urlencode "defaults=$FCAMP" --data-urlencode "data[0][rule_id]=none" "${RULE_OK[@]}" \
  --data-urlencode "data[0][criteria][0][criteria_id]=none" --data-urlencode "data[0][redirects][0][id]=none" --data-urlencode "data[0][redirects][0][type]=url" --data-urlencode "data[0][redirects][0][value]=https://x.example/"
foreign_rules "landing page as a redirect" --data-urlencode "default_type=lp" --data-urlencode "defaults=$ALP" --data-urlencode "data[0][rule_id]=none" "${RULE_OK[@]}" \
  --data-urlencode "data[0][criteria][0][criteria_id]=none" --data-urlencode "data[0][redirects][0][id]=none" --data-urlencode "data[0][redirects][0][type]=lp" --data-urlencode "data[0][redirects][0][value]=$FLP"
foreign_rules "rule" --data-urlencode "default_type=lp" --data-urlencode "defaults=$ALP" --data-urlencode "data[0][rule_id]=$FRULE" "${RULE_OK[@]}" \
  --data-urlencode "data[0][criteria][0][criteria_id]=none" --data-urlencode "data[0][redirects][0][id]=none" --data-urlencode "data[0][redirects][0][type]=url" --data-urlencode "data[0][redirects][0][value]=https://x.example/"
foreign_rules "criterion" --data-urlencode "default_type=lp" --data-urlencode "defaults=$ALP" --data-urlencode "data[0][rule_id]=none" "${RULE_OK[@]}" \
  --data-urlencode "data[0][criteria][0][criteria_id]=$FCRIT" --data-urlencode "data[0][redirects][0][id]=none" --data-urlencode "data[0][redirects][0][type]=url" --data-urlencode "data[0][redirects][0][value]=https://x.example/"
foreign_rules "redirect" --data-urlencode "default_type=lp" --data-urlencode "defaults=$ALP" --data-urlencode "data[0][rule_id]=$RULE" "${RULE_OK[@]}" \
  --data-urlencode "data[0][criteria][0][criteria_id]=none" --data-urlencode "data[0][redirects][0][id]=$FRED" --data-urlencode "data[0][redirects][0][type]=url" --data-urlencode "data[0][redirects][0][value]=https://x.example/"
eq "$(Q "SELECT CONCAT(rotator_id,'|',rule_name) FROM 202_rotator_rules WHERE id=$FRULE")" "$FROT|Foreign Rule" "the other account's rule is where it was"
eq "$(Q "SELECT CONCAT(rotator_id,'|',rule_id,'|',value) FROM 202_rotator_rules_criteria WHERE id=$FCRIT")" "$FROT|$FRULE|FR" "and so is its criterion"
eq "$(Q "SELECT CONCAT(rule_id,'|',redirect_url) FROM 202_rotator_rules_redirects WHERE id=$FRED")" "$FRULE|https://foreign.example/r" "and its redirect"
eq "$(Q "SELECT CONCAT(IFNULL(default_lp,''),'|',IFNULL(default_campaign,'')) FROM 202_rotators WHERE id=$ROT")" "$BEFORE_R" "and this redirector's default did not move"
eq "$(Q "SELECT COUNT(*) FROM 202_rotator_rules WHERE rotator_id=$ROT")" "1" "nor did its rules"

# Saving a form that names another account's record by its id: refused in
# the page's words, with the row as it was. Every other field is this
# account's own, so the owner check is the one that refuses. The traffic
# source rename wrote the session's user_id over the owner's (TB9B).
row_of() { Q "SELECT * FROM $1 WHERE $2 = $3" | md5sum; }
foreign_save() { # label table column id url sentence args...
  local label="$1" table="$2" column="$3" id="$4" url="$5" sentence="$6" before; shift 6
  before=$(row_of "$table" "$column" "$id")
  get "$url" "$P"; T=$(token_of "$P")
  post "$url" "$OUT/f-save.html" --data-urlencode "token=$T" "$@"
  has "$OUT/f-save.html" "$sentence" "$label is refused in the page's words"
  eq "$(row_of "$table" "$column" "$id")" "$before" "and its row is as it was"
}
for id in "$FSRC" "${FSRC}abc" "0$FSRC"; do
  foreign_save "renaming another account's traffic source (ppc_network_id=$id)" 202_ppc_networks ppc_network_id "$FSRC" \
    "$SETUP/ppc_accounts.php?edit_ppc_network_id=$FSRC&edit_ppc_network_name=x" "That traffic source was not found on this account. Nothing was saved." \
    --data-urlencode "ppc_network_id=$id" --data-urlencode "ppc_network_name=Taken Source"
done
foreign_save "filing another account's traffic source account under this account's source" 202_ppc_accounts ppc_account_id "$FACC" \
  "$SETUP/ppc_accounts.php?edit_ppc_account_id=$FACC" "You are not authorized to modify another user&#039;s traffic source account" \
  --data-urlencode "ppc_network_id=$SRC" --data-urlencode "ppc_account_name=Taken Account" --data-urlencode "do_edit_ppc_account=1" \
  --data-urlencode "pixel_type_id[]=" --data-urlencode "pixel_code[]=" --data-urlencode "pixel_id[]="
foreign_save "renaming another account's category" 202_aff_networks aff_network_id "$FNET" \
  "$SETUP/aff_networks.php?edit_aff_network_id=$FNET" "You are not authorized to edit another users network" \
  --data-urlencode "aff_network_name=Taken Category"
foreign_save "editing another account's campaign" 202_aff_campaigns aff_campaign_id "$FCAMP" \
  "$SETUP/aff_campaigns.php?edit_aff_campaign_id=$FCAMP" "You are not authorized to modify another users campaign" \
  --data-urlencode "aff_campaign_id=$FCAMP" --data-urlencode "aff_network_id=$NET" --data-urlencode "aff_campaign_name=Taken Campaign" \
  --data-urlencode "aff_campaign_url=https://offer.example/?sub=[[subid]]" --data-urlencode "aff_campaign_payout=1" --data-urlencode "aff_campaign_cloaking=0"
foreign_save "editing another account's landing page" 202_landing_pages landing_page_id "$FLP" \
  "$SETUP/landing_pages.php?edit_landing_page_id=$FLP" "You are not authorized to modify another users campaign" \
  --data-urlencode "landing_page_id=$FLP" --data-urlencode "landing_page_type=1" --data-urlencode "aff_campaign_id=" \
  --data-urlencode "landing_page_nickname=Taken LP" --data-urlencode "landing_page_url=https://lp.example/taken"
foreign_save "editing another account's text ad" 202_text_ads text_ad_id "$FAD" \
  "$SETUP/text_ads.php?edit_text_ad_id=$FAD" "You are not authorized to modify another users campaign" \
  --data-urlencode "text_ad_id=$FAD" --data-urlencode "text_ad_type=0" --data-urlencode "aff_campaign_id=$CAMP" --data-urlencode "landing_page_id=0" \
  --data-urlencode "text_ad_name=Taken Ad" --data-urlencode "text_ad_headline=h" --data-urlencode "text_ad_description=d" --data-urlencode "text_ad_display_url=example.com"
foreign_save "renaming another account's redirector" 202_rotators id "$FROT" \
  "$SETUP/rotator.php" "That redirector was not found on this account. Nothing was saved." \
  --data-urlencode "edit_rotator=1" --data-urlencode "rotator_id=$FROT" --data-urlencode "rotator_name=Taken Redirector"
get "$SETUP/ppc_accounts.php" "$P"; T=$(token_of "$P")
ajax "$AJAX/custom_variables.php" "$OUT/v-foreign.txt" --data-urlencode "token=$T" --data-urlencode "ppc_network_id=$FSRC" --data-urlencode "post_vars=1" \
  --data-urlencode "vars[0][id]=false" --data-urlencode "vars[0][name]=Taken" --data-urlencode "vars[0][parameter]=taken" --data-urlencode "vars[0][placeholder]={taken}"
eq "$LAST_CODE" "404" "saving variables on another account's traffic source is answered 404"
has "$OUT/v-foreign.txt" "That traffic source is not yours, or it was removed." "in words"
eq "$(Q "SELECT COUNT(*) FROM 202_ppc_network_variables WHERE ppc_network_id=$FSRC")" "0" "and gives it no variable"

# Editing or copying another account's campaign opens the add form.
get "$SETUP/aff_campaigns.php?edit_aff_campaign_id=$FCAMP" "$OUT/c-foreign-edit.html"
has "$OUT/c-foreign-edit.html" '<h2 class="p202-panel__title">Add a campaign</h2>' "editing another account's campaign falls back to the add form"
hasnt "$OUT/c-foreign-edit.html" "Foreign Secret Campaign" "and shows nothing of it"
get "$SETUP/aff_campaigns.php?copy_aff_campaign_id=$FCAMP" "$OUT/c-foreign-copy.html"
has "$OUT/c-foreign-copy.html" '<h2 class="p202-panel__title">Add a campaign</h2>' "copying it does too"
hasnt "$OUT/c-foreign-copy.html" "Copy campaign" "rather than a copy panel"
get "$SETUP/aff_campaigns.php?edit_aff_campaign_id=$CAMP" "$OUT/c-own-edit.html"
has "$OUT/c-own-edit.html" '<h2 class="p202-panel__title">Edit campaign</h2>' "this account's own campaign still opens for editing"

# The DNI offer browser: the branches that make the network act for the
# account refuse a bare GET, and a POST without the token (#164).
for branch in "request_offer_access&type=request" "setup_offer" ; do
  get "$AJAX/dni_get_offers.php?$branch&dni=1&offer_id=5" "$OUT/dni-get.txt"
  has "$OUT/dni-get.txt" "Invalid token" "a bare GET of ${branch%%&*} is refused"
  eq "$(cat "$OUT/.code")" "403" "with a 403"
  ajax "$AJAX/dni_get_offers.php?$branch&dni=1&offer_id=5" "$OUT/dni-post.txt" --data-urlencode "token=wrong"
  eq "$LAST_CODE" "403" "a POST of ${branch%%&*} with a wrong token is answered 403"
  ajax "$AJAX/dni_get_offers.php?$branch&dni=1&offer_id=5" "$OUT/dni-ok.txt" --data-urlencode "token=$T"
  eq "$LAST_CODE" "200" "a POST of ${branch%%&*} with the token passes the guard (and finds no network 1 of this account's)"
  hasnt "$OUT/dni-ok.txt" "Invalid token" "without the refusal"
done
ajax "$AJAX/dni_get_offers.php?submit_offer_questions&dni=1&offer_id=5" "$OUT/dni-q.txt" --data-urlencode "token=wrong"
eq "$LAST_CODE" "403" "answering questions with a wrong token is answered 403"

# ─── Clean-up: the deletes that depend on everything above ─────────────
say "traffic sources: delete the account, then the source"
get "$SETUP/ppc_accounts.php" "$P"; T=$(token_of "$P")
get "$SETUP/ppc_accounts.php?delete_ppc_account_id=$ACC&delete_ppc_account_name=x&token=wrong" "$OUT/a-del-csrf.html"
eq "$(Q "SELECT ppc_account_deleted FROM 202_ppc_accounts WHERE ppc_account_id=$ACC")" "0" "a bad token deletes no account"
get "$SETUP/ppc_accounts.php?delete_ppc_account_id=$ACC&delete_ppc_account_name=x&token=$T" "$OUT/a-del.html"
eq "$(Q "SELECT ppc_account_deleted FROM 202_ppc_accounts WHERE ppc_account_id=$ACC")" "1" "remove soft-deletes the account"
get "$SETUP/ppc_accounts.php?delete_ppc_network_id=$SRC&delete_ppc_network_name=x&token=$T" "$OUT/s-del.html"
eq "$(Q "SELECT ppc_network_deleted FROM 202_ppc_networks WHERE ppc_network_id=$SRC")" "1" "remove soft-deletes the source"

say "rotators: delete"
get "$SETUP/rotator.php" "$P"; T=$(token_of "$P")
get "$SETUP/rotator.php?delete_rotator_id=$ROT&delete_rotator_name=x&token=$T" "$OUT/r-del.html"
eq "$(Q "SELECT COUNT(*) FROM 202_rotators WHERE id=$ROT")" "0" "remove deletes the redirector"
eq "$(Q "SELECT COUNT(*) FROM 202_rotator_rules WHERE rotator_id=$ROT")" "0" "and its rules"

printf '\n\033[1mLive pass: %d passed, %d failed\033[0m  (artifacts: %s)\n' "$PASS" "$FAIL" "$OUT"
[ "$FAIL" = 0 ]
