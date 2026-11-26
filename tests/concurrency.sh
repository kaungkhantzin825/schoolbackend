#!/usr/bin/env bash
# ──────────────────────────────────────────────────────────────────────
#  ACVR concurrency suite — the credit ledger under simultaneous requests.
#
#  `php artisan serve` handles ONE request at a time, so a single server can
#  never expose a race: requests simply queue. This suite needs several
#  servers on the same database, and fires one request at each at once.
#
#    for p in 8899 8901 8902 8903; do php artisan serve --port=$p & done
#    bash tests/concurrency.sh
#
#  LOCAL dev database only — it creates accounts and moves credits.
# ──────────────────────────────────────────────────────────────────────
set -u
cd "$(dirname "$0")/.."

PORTS=(${PORTS:-8899 8901 8902 8903})
ROUNDS="${ROUNDS:-8}"
EMAIL="regtest-race@example.com"
pass=0; fail=0
OUT="$(mktemp -d)"

check() {
  if [ "$2" = "$3" ]; then echo "  PASS  $1 (got $3)"; pass=$((pass+1));
  else echo "  FAIL  $1 (expected $2, got $3)"; fail=$((fail+1)); fi
}
tinker() { php artisan tinker --execute="$1" 2>&1 | tail -1; }
api() { echo "http://127.0.0.1:${PORTS[$1]}/api"; }

for i in "${!PORTS[@]}"; do
  if [ "$(curl -s -o /dev/null -w '%{http_code}' "$(api "$i")/universities/search?q=a" -H Accept:application/json)" != 200 ]; then
    echo "Server on port ${PORTS[$i]} is not running."; exit 2
  fi
done

cleanup() {
  tinker "
    \$ids = App\Models\User::where('email','$EMAIL')->pluck('id');
    App\Models\CreditTransaction::whereIn('user_id',\$ids)->delete();
    App\Models\TopUpRequest::whereIn('user_id',\$ids)->delete();
    App\Models\VerificationLog::where('verifier_email','$EMAIL')->delete();
    App\Models\UserActivityLog::where('user_email','$EMAIL')->delete();
    App\Models\User::whereIn('id',\$ids)->delete(); echo 'ok';" >/dev/null
}

php artisan cache:clear >/dev/null 2>&1
cleanup
UID_=$(tinker "echo App\Models\User::create(['name'=>'Race Test','email'=>'$EMAIL','password'=>Hash::make('RaceTest12345'),'role'=>'verifier'])->id;")

login() {
  curl -s -X POST "$(api 0)/login" -H Accept:application/json -H 'Content-Type: application/json' \
    -d "{\"email\":\"$1\",\"password\":\"$2\"}" | sed -n 's/.*"token":"\([^"]*\)".*/\1/p'
}
VTOK=$(login "$EMAIL" RaceTest12345)
ATOK=$(login mary@tech.edu password123)          # registrar of university 4
STOK=$(login superadmin@system.com password123)
[ -n "$VTOK" ] && [ -n "$ATOK" ] && [ -n "$STOK" ] || { echo "SETUP FAIL: login"; cleanup; exit 1; }

balance()  { tinker "echo App\Models\User::find($UID_)->credit_balance;"; }
setbal()   { tinker "\$u=App\Models\User::find($UID_); App\Support\CreditLedger::adjust(\$u, $1 - \$u->credit_balance, 'race setup'); echo 'ok';" >/dev/null; }
count200() { cat "$OUT"/*.code 2>/dev/null | grep -c "^$1$"; }

# Fire the same request at every server at once. Args after the method/path
# are passed to curl. Each response code lands in its own file.
burst() {
  local method=$1 path=$2 token=$3; shift 3
  rm -f "$OUT"/*.code
  for i in "${!PORTS[@]}"; do
    curl -s -o /dev/null -w '%{http_code}\n' -X "$method" "$(api "$i")$path" \
      -H Accept:application/json -H "Authorization: Bearer $token" "$@" > "$OUT/$i.code" &
  done
  wait
}

ARCHIVE='{"university_id":4,"graduate_name":"Race Archive","father_name":"U Race","degree":"B.E","graduation_year":2005}'
INSTANT='{"university_id":4,"graduate_name":"Mg Mg","father_name":"U Tin","degree":"B.E","graduation_year":2023}'

# ══════════════════════════════════════════════════════════════════════
echo "=== 1. Spending the last credits ($ROUNDS bursts of ${#PORTS[@]}) ==="
ok=0; overspent=0
for r in $(seq 1 "$ROUNDS"); do
  setbal 1
  burst POST /verify "$VTOK" -H 'Content-Type: application/json' -d "$INSTANT"
  ok=$((ok + $(count200 200)))
  [ "$(balance)" -lt 0 ] && overspent=$((overspent+1))
done
check "exactly one check succeeds per credit"  "$ROUNDS" "$ok"
check "balance never goes negative"            0 "$overspent"

# ══════════════════════════════════════════════════════════════════════
echo "=== 2. Approving one top-up from several admin tabs at once ==="
setbal 0
IDS=$(tinker "echo collect(range(1,$ROUNDS))->map(fn() => App\Models\TopUpRequest::create(['user_id'=>$UID_,'credits'=>10,'amount_mmk'=>10000,'method'=>'bank_transfer','status'=>'pending'])->id)->implode(' ');")
multi=0
for id in $IDS; do
  burst PATCH "/billing/admin/top-ups/$id" "$STOK" -H 'Content-Type: application/json' -d '{"status":"approved"}'
  [ "$(count200 200)" -ne 1 ] && multi=$((multi+1))
done
check "each top-up approved exactly once"      0 "$multi"
check "credits issued = 10 x top-ups"          $((ROUNDS * 10)) "$(balance)"

# ══════════════════════════════════════════════════════════════════════
echo "=== 3. Rejecting one archive request from several tabs at once ==="
setbal $((ROUNDS * 5))
LOGS=""
for r in $(seq 1 "$ROUNDS"); do
  LOGS="$LOGS $(curl -s -X POST "$(api 0)/verify" -H Accept:application/json -H "Authorization: Bearer $VTOK" \
    -H 'Content-Type: application/json' -d "$ARCHIVE" | sed -n 's/.*"log_id":\([0-9]*\).*/\1/p')"
done
check "all archive requests charged"           0 "$(balance)"
for id in $LOGS; do
  burst POST "/verification-logs/$id/resolve" "$ATOK" -H 'Content-Type: application/json' -d '{"action":"reject","notes":"race"}'
done
check "refunded exactly once per request"      $((ROUNDS * 5)) "$(balance)"
check "one refund row per request"             "$ROUNDS" \
  "$(tinker "echo App\Models\CreditTransaction::where('user_id',$UID_)->where('type','refund')->count();")"

# ══════════════════════════════════════════════════════════════════════
echo "=== 4. Submitting several top-up requests at once ==="
tinker "App\Models\TopUpRequest::where('user_id',$UID_)->where('status','pending')->delete(); echo 'ok';" >/dev/null
burst POST /billing/top-ups "$VTOK" -H 'Content-Type: application/json' -d '{"credits":5,"reference":"RACE"}'
check "only one pending top-up is created"     1 \
  "$(tinker "echo App\Models\TopUpRequest::where('user_id',$UID_)->where('status','pending')->count();")"

# ══════════════════════════════════════════════════════════════════════
echo "=== 5. Ledger integrity ==="
check "ledger sum equals balance"              yes \
  "$(tinker "\$u=App\Models\User::find($UID_); echo App\Models\CreditTransaction::where('user_id',\$u->id)->sum('amount')==\$u->credit_balance?'yes':'no';")"
check "no ledger row has a negative balance"   0 \
  "$(tinker "echo App\Models\CreditTransaction::where('user_id',$UID_)->where('balance_after','<',0)->count();")"

cleanup
rm -rf "$OUT"
echo
echo "RESULT: $pass passed, $fail failed"
[ "$fail" -eq 0 ]
