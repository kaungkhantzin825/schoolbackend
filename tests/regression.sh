#!/usr/bin/env bash
# ──────────────────────────────────────────────────────────────────────
#  ACVR regression suite — security boundaries + the credit ledger.
#
#  Lives in the repo on purpose: an earlier copy was kept in a temporary
#  folder and was lost, which left the authorization fixes unprotected.
#
#  Run against a LOCAL dev database only — it creates and deletes test
#  accounts and moves credits.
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
    App\Models\CreditTransaction::whereIn('user_id',\$ids)->delete();
    App\Models\TopUpRequest::whereIn('user_id',\$ids)->delete();
    App\Models\VerificationLog::where('verifier_email','like','regtest%@example.com')->delete();
    App\Models\RegistrationRequest::where('email','like','regtest%@example.com')->delete();
    App\Models\UserActivityLog::where('user_email','like','regtest%@example.com')->delete();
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
for ep in users students degrees universities/stats registrations billing/summary billing/admin/top-ups; do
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
echo "=== E. Billing — authorization ==="
check "verifier cannot list all top-ups"      403 "$(code "$API/billing/admin/top-ups" -H "Authorization: Bearer $VTOK" $H)"
check "verifier cannot grant itself credits"  403 "$(code -X POST "$API/billing/admin/users/$VID/adjust" -H "Authorization: Bearer $VTOK" $H -H 'Content-Type: application/json' -d '{"credits":9999,"reason":"x"}')"

echo "=== F. Billing — charging ==="
check "new verifier starts at 0 credits"      0   "$(body "$API/billing/summary" -H "Authorization: Bearer $VTOK" $H | json balance)"
check "verify with 0 credits is refused"      402 "$(code -X POST "$API/verify" -H "Authorization: Bearer $VTOK" $H -H 'Content-Type: application/json' -d "$VERIFY_BODY")"
check "refusal leaves no unbilled log"        0   "$(body "$API/verification-logs" -H "Authorization: Bearer $VTOK" $H | json total)"
STAFF_RES=$(body -X POST "$API/verify" -H "Authorization: Bearer $ATOK" $H -H 'Content-Type: application/json' -d "$VERIFY_BODY")
STAFF_LOG=$(echo "$STAFF_RES" | json log_id)
check "staff verifying is never charged"      0   "$(echo "$STAFF_RES" | json credits_charged)"

echo "=== G. Billing — top-ups ==="
STOK=$(tok superadmin@system.com password123)
check "client-supplied MMK amount is ignored" 50000 \
  "$(body -X POST "$API/billing/top-ups" -H "Authorization: Bearer $VTOK" $H -H 'Content-Type: application/json' -d '{"credits":50,"amount_mmk":1,"reference":"REG-1"}' | json amount_mmk)"
check "second pending top-up is refused"      422 "$(code -X POST "$API/billing/top-ups" -H "Authorization: Bearer $VTOK" $H -H 'Content-Type: application/json' -d '{"credits":5}')"
check "credits not issued before approval"    0   "$(body "$API/billing/summary" -H "Authorization: Bearer $VTOK" $H | json balance)"

TUID=$(tinker "echo App\Models\TopUpRequest::where('user_id',$VID)->value('id');")
check "verifier cannot approve own top-up"   403 "$(code -X PATCH "$API/billing/admin/top-ups/$TUID" -H "Authorization: Bearer $VTOK" $H -H 'Content-Type: application/json' -d '{"status":"approved"}')"
check "super admin approves the top-up"       200 "$(code -X PATCH "$API/billing/admin/top-ups/$TUID" -H "Authorization: Bearer $STOK" $H -H 'Content-Type: application/json' -d '{"status":"approved"}')"
check "balance credited exactly once"         50  "$(body "$API/billing/summary" -H "Authorization: Bearer $VTOK" $H | json balance)"
check "re-approving is refused"               422 "$(code -X PATCH "$API/billing/admin/top-ups/$TUID" -H "Authorization: Bearer $STOK" $H -H 'Content-Type: application/json' -d '{"status":"approved"}')"
check "balance unchanged after re-approve"    50  "$(body "$API/billing/summary" -H "Authorization: Bearer $VTOK" $H | json balance)"

echo "=== H. Billing — spend and refund ==="
ILOG=$(body -X POST "$API/verify" -H "Authorization: Bearer $VTOK" $H -H 'Content-Type: application/json' -d "$VERIFY_BODY" | json log_id)
check "signed-in verify works when funded"    yes "$([ -n "$ILOG" ] && echo yes || echo no)"
check "instant check costs 1"                 49  "$(body "$API/billing/summary" -H "Authorization: Bearer $VTOK" $H | json balance)"

LOG=$(body -X POST "$API/verify" -H "Authorization: Bearer $VTOK" $H -H 'Content-Type: application/json' \
  -d '{"university_id":4,"graduate_name":"Regression Archive","father_name":"U Old","degree":"B.E","graduation_year":2005}' | json log_id)
check "archive review costs 5"                44  "$(body "$API/billing/summary" -H "Authorization: Bearer $VTOK" $H | json balance)"

check "registrar rejects the archive request" 200 "$(code -X POST "$API/verification-logs/$LOG/resolve" -H "Authorization: Bearer $ATOK" $H -H 'Content-Type: application/json' -d '{"action":"reject","notes":"Not in archives"}')"
check "rejection refunds the 5 credits"       49  "$(body "$API/billing/summary" -H "Authorization: Bearer $VTOK" $H | json balance)"

check "ledger reconciles with the balance"    "yes" \
  "$(tinker "\$u=App\Models\User::find($VID); echo App\Models\CreditTransaction::where('user_id',\$u->id)->sum('amount')==\$u->credit_balance?'yes':'no';")"

# ══════════════════════════════════════════════════════════════════════
echo "=== I. Legitimate access still works ==="
check "super admin lists users"         200 "$(code "$API/users" -H "Authorization: Bearer $STOK" $H)"
check "super admin reads stats"         200 "$(code "$API/universities/stats" -H "Authorization: Bearer $STOK" $H)"
check "super admin lists top-ups"       200 "$(code "$API/billing/admin/top-ups" -H "Authorization: Bearer $STOK" $H)"
check "uni admin lists own students"    200 "$(code "$API/students" -H "Authorization: Bearer $ATOK" $H)"
check "uni admin lists own degrees"     200 "$(code "$API/degrees" -H "Authorization: Bearer $ATOK" $H)"
check "public university search works" 200 "$(code "$API/universities/search?q=Tech" $H)"

# ══════════════════════════════════════════════════════════════════════
bal()   { body "$API/billing/summary" -H "Authorization: Bearer $VTOK" $H | json balance; }
vpost() { body -X POST "$API/verify" -H "Authorization: Bearer $VTOK" $H -H 'Content-Type: application/json' -d "$1"; }
vcode() { code -X POST "$API/verify" -H "Authorization: Bearer $VTOK" $H -H 'Content-Type: application/json' -d "$1"; }
resolve() { code -X POST "$API/verification-logs/$1/resolve" -H "Authorization: Bearer $ATOK" $H -H 'Content-Type: application/json' -d "$2"; }

echo "=== J. Input validation ==="
B=$(bal)
LONG=$(printf 'A%.0s' $(seq 1 300))
check "300-char name is a 422, not a 500"     422 "$(vcode "{\"university_id\":4,\"graduate_name\":\"$LONG\",\"father_name\":\"U\",\"degree\":\"B\",\"graduation_year\":2023}")"
check "year 2300 is a 422, not a 500"         422 "$(vcode '{"university_id":4,"graduate_name":"X","father_name":"U","degree":"B","graduation_year":2300}')"
check "negative year is a 422, not a 500"     422 "$(vcode '{"university_id":4,"graduate_name":"X","father_name":"U","degree":"B","graduation_year":-5}')"
check "unknown university is a 422"           422 "$(vcode '{"university_id":999999,"graduate_name":"X","father_name":"U","degree":"B","graduation_year":2023}')"
check "missing fields are a 422"              422 "$(vcode '{"university_id":4}')"
check "rejected input costs nothing"          "$B" "$(bal)"

# `%` and `_` are LIKE wildcards. Unescaped, they matched every graduate of
# the year and returned a real person's NRC and date of birth.
check "name '%' does not match everyone"      not_found "$(vpost '{"university_id":4,"graduate_name":"%","father_name":"%","degree":"%","graduation_year":2023}' | json result)"
check "name '_' does not match everyone"      not_found "$(vpost '{"university_id":4,"graduate_name":"_","father_name":"_","degree":"_","graduation_year":2023}' | json result)"
check "SQL quote in name is just text"        not_found "$(vpost "{\"university_id\":4,\"graduate_name\":\"' OR '1'='1\",\"father_name\":\"x\",\"degree\":\"x\",\"graduation_year\":2023}" | json result)"
check "Myanmar-script name is accepted"       200 "$(vcode '{"university_id":4,"graduate_name":"မောင်မောင်","father_name":"ဦးတင်","degree":"B.E","graduation_year":2025}')"
check "search with SQL is harmless"           200 "$(code "$API/universities/search?q=%27%20OR%201%3D1%20--" $H)"

for c in 0 -5 1.5 '"abc"' 100001; do
  check "top-up of $c credits is a 422"       422 "$(code -X POST "$API/billing/top-ups" -H "Authorization: Bearer $VTOK" $H -H 'Content-Type: application/json' -d "{\"credits\":$c}")"
done
check "external slip link is a 422"           422 "$(code -X POST "$API/billing/top-ups" -H "Authorization: Bearer $VTOK" $H -H 'Content-Type: application/json' -d '{"credits":5,"slip_url":"https://evil.example/slip.png"}')"
check "admin adjust of 0 is a 422"            422 "$(code -X POST "$API/billing/admin/users/$VID/adjust" -H "Authorization: Bearer $STOK" $H -H 'Content-Type: application/json' -d '{"credits":0,"reason":"x"}')"

# per_page=-1 used to remove the LIMIT entirely (every row, or a 500).
for ep in users activity-logs registrations billing/admin/top-ups; do
  check "/$ep?per_page=-1 falls back to 50"   50 "$(body "$API/$ep?per_page=-1" -H "Authorization: Bearer $STOK" $H | json per_page)"
done
check "/students?per_page=-1 falls back to 20" 20 "$(body "$API/students?per_page=-1" -H "Authorization: Bearer $ATOK" $H | json per_page)"
check "/users?per_page=999999 is capped"      200 "$(body "$API/users?per_page=999999" -H "Authorization: Bearer $STOK" $H | json per_page)"

# ══════════════════════════════════════════════════════════════════════
echo "=== K. Registrar decisions ==="
B=$(bal)
check "cannot reject an already-verified check" 422 "$(resolve "$ILOG" '{"action":"reject","notes":"flip"}')"
check "...so its credit is not refunded"        "$B" "$(bal)"
check "cannot decide the same request twice"    422 "$(resolve "$LOG" '{"action":"reject"}')"
check "...so the refund is not paid twice"      "$B" "$(bal)"

ALOG=$(vpost '{"university_id":4,"graduate_name":"Regtest Archive Grad","father_name":"U Regtest","degree":"B.E","graduation_year":2004}' | json log_id)
B=$(bal)
check "approve without identity details is refused" 422 "$(resolve "$ALOG" '{"action":"approve"}')"
check "approve with details creates the record"     200 "$(resolve "$ALOG" '{"action":"approve","nrc_number":"12/REGTEST(N)000001","date_of_birth":"1980-01-01","gender":"Male","archive_ref":"REG-ARC-1"}')"
check "an approval is not refunded"                 "$B" "$(bal)"
check "ledger still reconciles"                     yes \
  "$(tinker "\$u=App\Models\User::find($VID); echo App\Models\CreditTransaction::where('user_id',\$u->id)->sum('amount')==\$u->credit_balance?'yes':'no';")"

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
check "slip named .php is refused"            422 "$(code -X POST "$API/billing/upload-slip" -H "Authorization: Bearer $VTOK" $H -F "slip=@$(fpath "$FX/slip.php");type=image/png")"
U=$(upload billing/upload-slip "$VTOK" slip "$FX/slip.pdf" application/pdf | stored); UPLOADED="$UPLOADED $U"
check "PDF slip is accepted as .pdf"          pdf "${U##*.}"
check "anonymous slip upload is refused"      401 "$(code -X POST "$API/billing/upload-slip" $H -F "slip=@$(fpath "$FX/slip.pdf");type=application/pdf")"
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

for u in $UPLOADED; do [ -n "$u" ] && rm -f "public$u"; done
tinker "App\Models\VerificationLog::where('verifier_email','like','regtest%@example.com')->update(['student_id'=>null]); App\Models\Student::where('nrc_number','like','%REGTEST%')->delete(); echo 'ok';" >/dev/null

cleanup
[ -n "${STAFF_LOG:-}" ] && tinker "App\Models\VerificationLog::whereKey((int) '$STAFF_LOG')->delete(); echo 'ok';" >/dev/null
echo
echo "RESULT: $pass passed, $fail failed"
[ "$fail" -eq 0 ]
