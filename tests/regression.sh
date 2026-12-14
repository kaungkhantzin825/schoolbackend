#!/usr/bin/env bash
# ──────────────────────────────────────────────────────────────────────
#  ACVR regression suite — security boundaries + card payments.
#
#  Lives in the repo on purpose: an earlier copy was kept in a temporary
#  folder and was lost, which left the authorization fixes unprotected.
#
#  Run against a LOCAL dev database only — it creates and deletes test
#  accounts and simulated card payments.
#
#    php artisan serve --port=8899      (in another terminal)
#    bash tests/regression.sh
#
#  Override the target with:  API=http://127.0.0.1:8000/api bash tests/regression.sh
# ──────────────────────────────────────────────────────────────────────
set -u
cd "$(dirname "$0")/.."

API="${API:-http://127.0.0.1:8899/api}"
pass=0; fail=0

code() { curl -s -o /dev/null -w "%{http_code}" "$@"; }
body() { curl -s "$@"; }
json() { sed -n "s/.*\"$1\":\([^,}]*\).*/\1/p" | head -1 | tr -d '"'; }

check() { # check <name> <expected> <actual>
  if [ "$2" = "$3" ]; then echo "  PASS  $1 (got $3)"; pass=$((pass+1));
  else echo "  FAIL  $1 (expected $2, got $3)"; fail=$((fail+1)); fi
}

tinker() { php artisan tinker --execute="$1" 2>&1 | tail -1; }

tok() {
  body -X POST "$API/login" -H 'Accept: application/json' -H 'Content-Type: application/json' \
    -d "{\"email\":\"$1\",\"password\":\"$2\"}" | json token
}

H='-H Accept:application/json'

cleanup() {
  tinker "
    \$ids = App\Models\User::where('email','like','regtest%@example.com')->pluck('id');
    App\Models\VerificationOrder::whereIn('user_id',\$ids)->get()->each(function(\$o){ if(!empty(\$o->payload['document_file'])) @unlink(public_path('uploads/verification-documents/'.basename(\$o->payload['document_file']))); \$o->delete(); });
    App\Models\VerificationLog::where('verifier_email','like','regtest%@example.com')->delete();
    App\Models\RegistrationRequest::where('email','like','regtest%@example.com')->delete();
    App\Models\UserActivityLog::where('user_email','like','regtest%@example.com')->delete();
    Laravel\Sanctum\PersonalAccessToken::where('tokenable_type',App\Models\User::class)->whereIn('tokenable_id',\$ids)->delete();
    App\Models\User::whereIn('id',\$ids)->delete();
    echo 'ok';" >/dev/null
}

if [ "$(code "$API/universities/search?q=a" $H)" != "200" ]; then
  echo "Cannot reach $API — start the server first:  php artisan serve --port=8899"
  exit 2
fi

# Rate limiters would otherwise block repeat runs (registration is 5/hour).
php artisan cache:clear >/dev/null 2>&1
cleanup

VERIFY_BODY='{"university_id":4,"graduate_name":"Mg Mg","father_name":"U Tin","degree":"B.E","graduation_year":2023}'

register() { # register <email> -> token
  body -X POST "$API/registrations" $H -H 'Content-Type: application/json' \
    -d "{\"full_name\":\"Reg Test\",\"email\":\"$1\",\"password\":\"RegTest12345\",\"password_confirmation\":\"RegTest12345\",\"organization_name\":\"RegOrg\",\"organization_type\":\"Other\",\"country\":\"Other\",\"email_verified\":true,\"agreed_terms\":true,\"agreed_privacy\":true}" \
    | json token
}

# ══════════════════════════════════════════════════════════════════════
echo "=== A. Public attack surface ==="
check "public /register route is gone" 404 \
  "$(code -X POST "$API/register" $H -H 'Content-Type: application/json' \
     -d '{"name":"X","email":"x@evil.com","password":"password123","password_confirmation":"password123","role":"super_admin"}')"

check "anonymous university profile hides students" "no-students" \
  "$(body "$API/universities/4" $H | grep -q '"students":\[' && echo LEAK || echo no-students)"

check "registration cannot hijack an existing account" 422 \
  "$(code -X POST "$API/registrations" $H -H 'Content-Type: application/json' \
     -d '{"full_name":"A","email":"superadmin@system.com","password":"Hijack12345","password_confirmation":"Hijack12345","organization_name":"E","organization_type":"Other","country":"Other","agreed_terms":true,"agreed_privacy":true}')"

check "anonymous verify is blocked" 401 \
  "$(code -X POST "$API/verify" $H -H 'Content-Type: application/json' -d "$VERIFY_BODY")"

echo "=== B. Unauthenticated access to protected endpoints ==="
for ep in users students degrees universities/stats registrations admin/payments verify/pricing; do
  check "anon cannot GET /$ep" 401 "$(code "$API/$ep" $H)"
done

# ══════════════════════════════════════════════════════════════════════
VTOK=$(register regtest1@example.com)
if [ -z "$VTOK" ]; then echo "  SETUP FAIL: could not register a verifier"; exit 1; fi
VID=$(tinker "echo App\Models\User::where('email','regtest1@example.com')->value('id');")

echo "=== C. Verifier privilege boundaries ==="
check "verifier cannot list users"         403 "$(code "$API/users" -H "Authorization: Bearer $VTOK" $H)"
check "verifier cannot create super admin" 403 "$(code -X POST "$API/users" -H "Authorization: Bearer $VTOK" $H -H 'Content-Type: application/json' -d '{"name":"E","email":"e@evil.com","password":"password123","role":"super_admin"}')"
check "verifier cannot read students"      403 "$(code "$API/students/1" -H "Authorization: Bearer $VTOK" $H)"
check "verifier cannot delete university"  403 "$(code -X DELETE "$API/universities/1" -H "Authorization: Bearer $VTOK" $H)"
check "verifier cannot list degrees"       403 "$(code "$API/degrees" -H "Authorization: Bearer $VTOK" $H)"
check "verifier cannot resolve requests"   403 "$(code -X POST "$API/verification-logs/1/resolve" -H "Authorization: Bearer $VTOK" $H -H 'Content-Type: application/json' -d '{"action":"approve"}')"
check "verifier sees only own logs"        0   "$(body "$API/verification-logs" -H "Authorization: Bearer $VTOK" $H | json total)"

echo "=== D. Cross-tenant isolation (university admin) ==="
ATOK=$(tok mary@tech.edu password123)   # administers university 4; students 1-2 belong to university 1
check "uni admin cannot read other uni's student"   403 "$(code "$API/students/1" -H "Authorization: Bearer $ATOK" $H)"
check "uni admin cannot delete other uni's student" 403 "$(code -X DELETE "$API/students/1" -H "Authorization: Bearer $ATOK" $H)"
check "uni admin cannot edit other university"      403 "$(code -X PUT "$API/universities/1" -H "Authorization: Bearer $ATOK" $H -H 'Content-Type: application/json' -d '{"name":"Hacked"}')"
check "uni admin cannot create super admin"         403 "$(code -X POST "$API/users" -H "Authorization: Bearer $ATOK" $H -H 'Content-Type: application/json' -d '{"name":"E","email":"e2@evil.com","password":"password123","role":"super_admin"}')"
check "uni admin cannot delete a university"        403 "$(code -X DELETE "$API/universities/1" -H "Authorization: Bearer $ATOK" $H)"

# ══════════════════════════════════════════════════════════════════════
STOK=$(tok superadmin@system.com password123)
MID=$(tinker "echo config('acvr.octoverse.merchant_id');")
P_RECENT=$(tinker "echo config('acvr.pricing.recent_mmk');")
P_ARCHIVE=$(tinker "echo config('acvr.pricing.archive_mmk');")
RECENT_YEAR=$(date +%Y)

mkorder() { # mkorder <kind> <amount> <php payload array> -> invoice
  local inv="RGT$RANDOM$RANDOM"
  tinker "App\Models\VerificationOrder::create(['user_id'=>$VID,'invoice_no'=>'$inv','kind'=>'$1','amount_mmk'=>$2,'payload'=>$3,'status'=>'pending']); echo 'ok';" >/dev/null
  echo "$inv"
}
enc() { tinker "echo App\Support\Octoverse::encrypt($1);"; }
cb()  { code -X POST "$API/billing/octoverse/callback" $H -H 'Content-Type: application/json' -d "{\"respCode\":\"0000\",\"respMsg\":\"Success\",\"data\":\"$1\"}"; }
okres() { # okres <invoice> <amount> [status] [respCode] [merchant]
  echo "['merchantID'=>'${5:-$MID}','invoiceNo'=>'$1','reqAmount'=>'$2.00','txnAmount'=>'$2.00','status'=>'${3:-SUCCESS}','respCode'=>'${4:-0000}','respMsg'=>'Success','currencyCode'=>'MMK','paymentCode'=>'VISAMASTER_MMK_GCARD','tranrefNo'=>'T$RANDOM']"
}
ostatus() { tinker "echo App\Models\VerificationOrder::where('invoice_no','$1')->value('status');"; }
olog()    { tinker "echo App\Models\VerificationOrder::where('invoice_no','$1')->value('verification_log_id') ?: 'none';"; }
nlogs()   { tinker "echo App\Models\VerificationLog::where('verifier_email','regtest1@example.com')->count();"; }
searchpayload() { echo "['university_id'=>4,'graduate_name'=>'$1','father_name'=>'$2','degree'=>'$3','graduation_year'=>$4,'notes'=>null]"; }
paidsearch() { # paidsearch <name> <father> <degree> <year> -> log id
  local price=$P_ARCHIVE; [ "$4" -ge $((RECENT_YEAR-2)) ] && price=$P_RECENT
  local inv; inv=$(mkorder search $price "$(searchpayload "$1" "$2" "$3" "$4")")
  cb "$(enc "$(okres "$inv" $price)")" >/dev/null
  olog "$inv"
}

echo "=== E. Payments — authorization ==="
check "verifier cannot list all payments"     403 "$(code "$API/admin/payments" -H "Authorization: Bearer $VTOK" $H)"
EINV=$(mkorder search $P_RECENT "$(searchpayload 'Auth Grad' 'U A' 'B.E' 2024)")
EID=$(tinker "echo App\Models\VerificationOrder::where('invoice_no','$EINV')->value('id');")
check "verifier cannot recheck a payment"     403 "$(code -X POST "$API/admin/payments/$EID/recheck" -H "Authorization: Bearer $VTOK" $H)"
check "checkout needs sign-in"                401 "$(code -X POST "$API/verify/checkout" $H -H 'Content-Type: application/json' -d "$VERIFY_BODY")"

echo "=== F. Payment is required ==="
check "verifier pricing says pay by card"     true  "$(body "$API/verify/pricing" -H "Authorization: Bearer $VTOK" $H | json requires_payment)"
check "staff pricing says no payment"         false "$(body "$API/verify/pricing" -H "Authorization: Bearer $ATOK" $H | json requires_payment)"
check "unpaid verify is refused"              402 "$(code -X POST "$API/verify" -H "Authorization: Bearer $VTOK" $H -H 'Content-Type: application/json' -d "$VERIFY_BODY")"
check "refusal leaves no log"                 0   "$(nlogs)"
STAFF_RES=$(body -X POST "$API/verify" -H "Authorization: Bearer $ATOK" $H -H 'Content-Type: application/json' -d "$VERIFY_BODY")
STAFF_LOG=$(echo "$STAFF_RES" | json log_id)
check "staff verify needs no payment"         yes "$([ -n "$STAFF_LOG" ] && echo yes || echo no)"

echo "=== G. Checkout ==="
R=$(body -X POST "$API/verify/checkout" -H "Authorization: Bearer $VTOK" $H -H 'Content-Type: application/json' -d "{\"university_id\":4,\"graduate_name\":\"Mg Mg\",\"father_name\":\"U Tin\",\"degree\":\"B.E\",\"graduation_year\":$RECENT_YEAR,\"amount_mmk\":1}")
if echo "$R" | grep -q 'not reachable'; then echo "  SKIP  live gateway unreachable";
else check "checkout returns the card page"   yes "$(echo "$R" | grep -q '"payment_url":"https:' && echo yes || echo no)"; fi
check "recent year priced from config"        "$P_RECENT" \
  "$(tinker "echo App\Models\VerificationOrder::where('user_id',$VID)->latest('id')->value('amount_mmk');")"
check "client-supplied amount is ignored"     yes "$([ "$(echo "$R" | json amount_mmk)" != "1" ] && echo yes || echo no)"
code -X POST "$API/verify/checkout" -H "Authorization: Bearer $VTOK" $H -H 'Content-Type: application/json' -d '{"university_id":4,"graduate_name":"Old","father_name":"U","degree":"B.E","graduation_year":2001}' >/dev/null
check "older year priced as archive"          "$P_ARCHIVE" \
  "$(tinker "echo App\Models\VerificationOrder::where('user_id',$VID)->latest('id')->value('amount_mmk');")"
check "checkout runs no check before paying"  0 "$(nlogs)"

echo "=== H. Paid verification ==="
INV1=$(mkorder search $P_RECENT "$(searchpayload 'Mg Mg' 'U Tin' 'B.E' 2023)")
check "callback with junk data refused"       400 "$(cb 'bm90LW91cnM=')"
check "callback with no data refused"         400 "$(code -X POST "$API/billing/octoverse/callback" $H)"
cb "$(enc "$(okres "$INV1" $P_RECENT SUCCESS 0000 OTHER0000000001)")" >/dev/null
check "result for another merchant ignored"   pending "$(ostatus "$INV1")"
cb "$(enc "$(okres "$INV1" $((P_RECENT - 1)))")" >/dev/null
check "underpaid order is not fulfilled"      none "$(olog "$INV1")"
check "...and runs no check"                  0 "$(nlogs)"
D=$(enc "$(okres "$INV1" $P_RECENT)")
check "valid callback answered 200"           200 "$(cb "$D")"
check "valid callback marks the order paid"   paid "$(ostatus "$INV1")"
check "paid order runs exactly one check"     1 "$(nlogs)"
cb "$D" >/dev/null; cb "$D" >/dev/null
check "replayed callback runs no second check" 1 "$(nlogs)"
check "own payment status readable"           200 "$(code "$API/payments/$INV1" -H "Authorization: Bearer $VTOK" $H)"
check "status carries the result once paid"   yes "$(body "$API/payments/$INV1" -H "Authorization: Bearer $VTOK" $H | grep -q '"log_id":' && echo yes || echo no)"
check "another user's payment is hidden"      404 "$(code "$API/payments/$INV1" -H "Authorization: Bearer $STOK" $H)"

INV2=$(mkorder search $P_RECENT "$(searchpayload 'Race Grad' 'U Race' 'B.E' 2024)")
D=$(enc "$(okres "$INV2" $P_RECENT)")
for i in 1 2 3 4 5 6 7 8; do cb "$D" >/dev/null & done; wait
check "8 simultaneous callbacks: one check"   2 "$(nlogs)"

INV3=$(mkorder search $P_RECENT "$(searchpayload 'Cancel Grad' 'U C' 'B.E' 2024)")
cb "$(enc "$(okres "$INV3" $P_RECENT FAIL 0027)")" >/dev/null
check "cancelled payment marked failed"       failed "$(ostatus "$INV3")"
check "cancelled payment runs no check"       2 "$(nlogs)"

INV4=$(mkorder search $P_RECENT "$(searchpayload 'Late Grad' 'U L' 'B.E' 2024)")
tinker "App\Models\VerificationOrder::where('invoice_no','$INV4')->update(['status'=>'failed','gateway_status'=>'EXPIRED_LOCAL']); echo 'ok';" >/dev/null
cb "$(enc "$(okres "$INV4" $P_RECENT)")" >/dev/null
check "late payment after local expiry honoured" 3 "$(nlogs)"

ILOG=$(tinker "echo App\Models\VerificationOrder::where('invoice_no','$INV1')->value('verification_log_id');")
LOG=$(paidsearch 'Regression Archive' 'U Old' 'B.E' 2005)
check "paid archive search queues a review"   pending "$(tinker "echo App\Models\VerificationLog::find($LOG)->status;")"

# ══════════════════════════════════════════════════════════════════════
echo "=== I. Legitimate access still works ==="
check "super admin lists users"         200 "$(code "$API/users" -H "Authorization: Bearer $STOK" $H)"
check "super admin reads stats"         200 "$(code "$API/universities/stats" -H "Authorization: Bearer $STOK" $H)"
check "super admin lists payments"      200 "$(code "$API/admin/payments" -H "Authorization: Bearer $STOK" $H)"
check "uni admin lists own students"    200 "$(code "$API/students" -H "Authorization: Bearer $ATOK" $H)"
check "uni admin lists own degrees"     200 "$(code "$API/degrees" -H "Authorization: Bearer $ATOK" $H)"
check "public university search works" 200 "$(code "$API/universities/search?q=Tech" $H)"

# ══════════════════════════════════════════════════════════════════════
norders() { tinker "echo App\Models\VerificationOrder::where('user_id',$VID)->count();"; }
vcode() { code -X POST "$API/verify/checkout" -H "Authorization: Bearer $VTOK" $H -H 'Content-Type: application/json' -d "$1"; }
spost() { body -X POST "$API/verify" -H "Authorization: Bearer $ATOK" $H -H 'Content-Type: application/json' -d "$1"; }
scode() { code -X POST "$API/verify" -H "Authorization: Bearer $ATOK" $H -H 'Content-Type: application/json' -d "$1"; }
resolve() { code -X POST "$API/verification-logs/$1/resolve" -H "Authorization: Bearer $ATOK" $H -H 'Content-Type: application/json' -d "$2"; }

echo "=== J. Input validation ==="
O=$(norders)
LONG=$(printf 'A%.0s' $(seq 1 300))
check "300-char name is a 422, not a 500"     422 "$(vcode "{\"university_id\":4,\"graduate_name\":\"$LONG\",\"father_name\":\"U\",\"degree\":\"B\",\"graduation_year\":2023}")"
check "year 2300 is a 422, not a 500"         422 "$(vcode '{"university_id":4,"graduate_name":"X","father_name":"U","degree":"B","graduation_year":2300}')"
check "negative year is a 422, not a 500"     422 "$(vcode '{"university_id":4,"graduate_name":"X","father_name":"U","degree":"B","graduation_year":-5}')"
check "unknown university is a 422"           422 "$(vcode '{"university_id":999999,"graduate_name":"X","father_name":"U","degree":"B","graduation_year":2023}')"
check "missing fields are a 422"              422 "$(vcode '{"university_id":4}')"
check "rejected input opens no payment"       "$O" "$(norders)"

JSTART=$(tinker "echo App\Models\VerificationLog::max('id');")
# `%` and `_` are LIKE wildcards. Unescaped, they matched every graduate of
# the year and returned a real person's NRC and date of birth.
check "name '%' does not match everyone"      not_found "$(spost '{"university_id":4,"graduate_name":"%","father_name":"%","degree":"%","graduation_year":2023}' | json result)"
check "name '_' does not match everyone"      not_found "$(spost '{"university_id":4,"graduate_name":"_","father_name":"_","degree":"_","graduation_year":2023}' | json result)"
check "SQL quote in name is just text"        not_found "$(spost "{\"university_id\":4,\"graduate_name\":\"' OR '1'='1\",\"father_name\":\"x\",\"degree\":\"x\",\"graduation_year\":2023}" | json result)"
check "Myanmar-script name is accepted"       200 "$(scode '{"university_id":4,"graduate_name":"မောင်မောင်","father_name":"ဦးတင်","degree":"B.E","graduation_year":2025}')"
check "search with SQL is harmless"           200 "$(code "$API/universities/search?q=%27%20OR%201%3D1%20--" $H)"
tinker "App\Models\VerificationLog::where('verifier_email','mary@tech.edu')->where('id','>',(int) '$JSTART')->delete(); echo 'ok';" >/dev/null

# per_page=-1 used to remove the LIMIT entirely (every row, or a 500).
for ep in users activity-logs registrations admin/payments; do
  check "/$ep?per_page=-1 falls back to 50"   50 "$(body "$API/$ep?per_page=-1" -H "Authorization: Bearer $STOK" $H | json per_page)"
done
check "/students?per_page=-1 falls back to 20" 20 "$(body "$API/students?per_page=-1" -H "Authorization: Bearer $ATOK" $H | json per_page)"
check "/users?per_page=999999 is capped"      200 "$(body "$API/users?per_page=999999" -H "Authorization: Bearer $STOK" $H | json per_page)"

# ══════════════════════════════════════════════════════════════════════
echo "=== K. Registrar decisions ==="
check "registrar rejects the archive request"   200 "$(resolve "$LOG" '{"action":"reject","notes":"Not in archives"}')"
check "cannot decide the same request twice"    422 "$(resolve "$LOG" '{"action":"reject"}')"
ISTAT=$(tinker "echo App\Models\VerificationLog::find($ILOG)->status;")
if [ "$ISTAT" != "pending" ]; then
  check "cannot reject a finished instant check" 422 "$(resolve "$ILOG" '{"action":"reject","notes":"flip"}')"
fi

ALOG=$(paidsearch 'Regtest Archive Grad' 'U Regtest' 'B.E' 2004)
check "approve without identity details is refused" 422 "$(resolve "$ALOG" '{"action":"approve"}')"
check "approve with details creates the record"     200 "$(resolve "$ALOG" '{"action":"approve","nrc_number":"12/REGTEST(N)000001","date_of_birth":"1980-01-01","gender":"Male","archive_ref":"REG-ARC-1"}')"

# ══════════════════════════════════════════════════════════════════════
echo "=== L. Uploads ==="
FX="$(mktemp -d)"
fpath() { if command -v cygpath >/dev/null 2>&1; then cygpath -w "$1"; else echo "$1"; fi; }
upload() { # upload <endpoint> <token> <field> <file> <mime> -> body
  body -X POST "$API/$1" -H "Authorization: Bearer $2" $H -F "$3=@$(fpath "$4");type=$5"
}
stored() { sed -n 's/.*"url":"\([^"]*\)".*/\1/p' | sed 's#\\/#/#g'; }
UPLOADED=""

# A real 1x1 PNG, with a <script> tail.
printf '\x89PNG\r\n\x1a\n\x00\x00\x00\rIHDR\x00\x00\x00\x01\x00\x00\x00\x01\x08\x06\x00\x00\x00\x1f\x15\xc4\x89\x00\x00\x00\x0dIDATx\x9cc\xf8\x0f\x00\x00\x01\x01\x00\x05\x18\xd8N\x00\x00\x00\x00IEND\xaeB`\x82<script>alert(1)</script>' > "$FX/evil.html"
printf '<?php echo shell_exec("id"); ?>' > "$FX/shell.php.png"
printf '%%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%%%EOF\n' > "$FX/slip.pdf"
cp "$FX/evil.html" "$FX/slip.php"
printf '<svg xmlns="http://www.w3.org/2000/svg" width="8" height="8"><script>alert(1)</script></svg>' > "$FX/script.svg"
printf '<svg xmlns="http://www.w3.org/2000/svg" width="8" height="8"><rect width="8" height="8" onload="alert(1)"/></svg>' > "$FX/onload.svg"
printf '<svg xmlns="http://www.w3.org/2000/svg" width="8" height="8"><rect width="8" height="8" fill="#1d4ed8"/></svg>' > "$FX/clean.svg"

U=$(upload students/upload-photo "$ATOK" photo "$FX/evil.html" image/png | stored); UPLOADED="$UPLOADED $U"
check "PNG named .html is stored as .png"     png "${U##*.}"
check "stored name is random, not uniqid()"   yes "$(echo "$U" | grep -qE '_[A-Za-z0-9]{40}\.png$' && echo yes || echo no)"
check "PHP disguised as .png is refused"      422 "$(code -X POST "$API/students/upload-photo" -H "Authorization: Bearer $ATOK" $H -F "photo=@$(fpath "$FX/shell.php.png");type=image/png")"
check "logo SVG with <script> is refused"     422 "$(code -X POST "$API/universities/upload-logo" -H "Authorization: Bearer $ATOK" $H -F "logo=@$(fpath "$FX/script.svg");type=image/svg+xml")"
check "logo SVG with onload= is refused"      422 "$(code -X POST "$API/universities/upload-logo" -H "Authorization: Bearer $ATOK" $H -F "logo=@$(fpath "$FX/onload.svg");type=image/svg+xml")"
U=$(upload universities/upload-logo "$ATOK" logo "$FX/clean.svg" image/svg+xml | stored); UPLOADED="$UPLOADED $U"
check "plain SVG logo is accepted"            svg "${U##*.}"
check "unpaid certificate upload is refused"  402 "$(code -X POST "$API/verify/upload" -H "Authorization: Bearer $VTOK" $H -F "university_id=4" -F "document=@$(fpath "$FX/slip.pdf");type=application/pdf")"
check "certificate named .php is refused"     422 "$(code -X POST "$API/verify/upload/checkout" -H "Authorization: Bearer $VTOK" $H -F "university_id=4" -F "document=@$(fpath "$FX/slip.php");type=image/png")"
check "anonymous certificate checkout refused" 401 "$(code -X POST "$API/verify/upload/checkout" $H -F "university_id=4" -F "document=@$(fpath "$FX/slip.pdf");type=application/pdf")"
DINV=$(mkorder document $P_ARCHIVE "['university_id'=>4,'notes'=>null,'document_file'=>'vreq_regtest.pdf','document_name'=>'Regtest Scan.pdf']")
cb "$(enc "$(okres "$DINV" $P_ARCHIVE)")" >/dev/null
check "paid upload queues a pending review"   pending \
  "$(tinker "echo App\Models\VerificationLog::find(App\Models\VerificationOrder::where('invoice_no','$DINV')->value('verification_log_id'))?->status;")"
rm -rf "$FX"

# ══════════════════════════════════════════════════════════════════════
echo "=== M. Sessions and accounts ==="
T2=$(tok regtest1@example.com RegTest12345)
check "logout succeeds"                       200 "$(code -X POST "$API/logout" -H "Authorization: Bearer $T2" $H)"
check "a logged-out token is dead"            401 "$(code "$API/me" -H "Authorization: Bearer $T2" $H)"
check "the other session is unaffected"       200 "$(code "$API/me" -H "Authorization: Bearer $VTOK" $H)"
check "a forged token is rejected"            401 "$(code "$API/me" -H "Authorization: Bearer 1|forgedforgedforgedforged" $H)"
check "wrong password is a 422"               422 "$(code -X POST "$API/login" $H -H 'Content-Type: application/json' -d '{"email":"regtest1@example.com","password":"WrongPass999"}')"
for i in 1 2 3 4 5; do code -X POST "$API/login" $H -H 'Content-Type: application/json' -d '{"email":"regtest-brute@example.com","password":"guess'$i'"}' >/dev/null; done
check "6th guess on one account is throttled" 429 "$(code -X POST "$API/login" $H -H 'Content-Type: application/json' -d '{"email":"regtest-brute@example.com","password":"guess6"}')"
check "/me never returns the password hash"   clean "$(body "$API/me" -H "Authorization: Bearer $VTOK" $H | grep -qiE '"password"|remember_token|\$2y\$' && echo LEAK || echo clean)"
check "user list never returns hashes"        clean "$(body "$API/users" -H "Authorization: Bearer $STOK" $H | grep -qiE '"password"|remember_token|\$2y\$' && echo LEAK || echo clean)"

# ══════════════════════════════════════════════════════════════════════
echo "=== N. Session expiry ==="
# Tokens are issued directly (not via /login) so this section does not trip
# the 5-per-minute login limit on the test account.
issue()  { tinker "echo App\Support\SessionTokens::issue(App\Models\User::find($VID),'regtest')['token'];"; }
settok() { tinker "Laravel\Sanctum\PersonalAccessToken::whereKey(${1%%|*})->update([$2]); echo 'ok';" >/dev/null; }
me()     { code "$API/me" -H "Authorization: Bearer $1" $H; }

LOGIN_RES=$(body -X POST "$API/login" $H -H 'Content-Type: application/json' -d '{"email":"superadmin@system.com","password":"password123"}')
check "login reports the idle limit"          30 "$(echo "$LOGIN_RES" | json idle_minutes)"
check "login reports when the session ends"   yes "$(echo "$LOGIN_RES" | grep -q '"expires_at":"20' && echo yes || echo no)"
check "GET /session answers while signed in"  200 "$(code "$API/session" -H "Authorization: Bearer $VTOK" $H)"
check "GET /session needs a session"          401 "$(code "$API/session" $H)"

T=$(issue); settok "$T" "'last_used_at'=>now()->subMinutes(29)"
check "29 minutes idle: still signed in"      200 "$(me "$T")"
T=$(issue); settok "$T" "'last_used_at'=>now()->subMinutes(31)"
check "31 minutes idle: signed out"           401 "$(me "$T")"
T=$(issue); settok "$T" "'expires_at'=>now()->subMinute()"
check "past its hard limit: signed out"       401 "$(me "$T")"
T=$(issue); settok "$T" "'expires_at'=>null,'created_at'=>now()->subHours(13),'last_used_at'=>now()"
check "pre-upgrade token older than 12h: out" 401 "$(me "$T")"
T=$(issue); settok "$T" "'last_used_at'=>now()->subMinutes(20)"
me "$T" >/dev/null
check "each request restarts the idle clock"  yes \
  "$(tinker "echo Laravel\Sanctum\PersonalAccessToken::find(${T%%|*})->last_used_at->gt(now()->subMinute())?'yes':'no';")"

for u in $UPLOADED; do [ -n "$u" ] && rm -f "public$u"; done
tinker "App\Models\VerificationLog::where('verifier_email','like','regtest%@example.com')->update(['student_id'=>null]); App\Models\Student::where('nrc_number','like','%REGTEST%')->delete(); echo 'ok';" >/dev/null

cleanup
[ -n "${STAFF_LOG:-}" ] && tinker "App\Models\VerificationLog::whereKey((int) '$STAFF_LOG')->delete(); echo 'ok';" >/dev/null
echo
echo "RESULT: $pass passed, $fail failed"
[ "$fail" -eq 0 ]
