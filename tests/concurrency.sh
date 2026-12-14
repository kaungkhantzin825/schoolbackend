#!/usr/bin/env bash
# ──────────────────────────────────────────────────────────────────────
#  ACVR concurrency suite — card payments and registrar decisions under
#  simultaneous requests.
#
#  `php artisan serve` handles ONE request at a time, so a single server can
#  never expose a race: requests simply queue. This suite needs several
#  servers on the same database, and fires one request at each at once.
#
#    for p in 8899 8901 8902 8903; do php artisan serve --port=$p & done
#    bash tests/concurrency.sh
#
#  LOCAL dev database only — it creates accounts and simulated payments.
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
    App\Models\VerificationOrder::whereIn('user_id',\$ids)->delete();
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
ATOK=$(login mary@tech.edu password123)          # registrar of university 4
[ -n "$ATOK" ] || { echo "SETUP FAIL: login"; cleanup; exit 1; }

MID=$(tinker "echo config('acvr.octoverse.merchant_id');")
count200() { cat "$OUT"/*.code 2>/dev/null | grep -c "^$1$"; }
nlogs()    { tinker "echo App\Models\VerificationLog::where('verifier_email','$EMAIL')->count();"; }

# Fire the same request at every server at once.
burst() {
  local method=$1 path=$2; shift 2
  rm -f "$OUT"/*.code
  for i in "${!PORTS[@]}"; do
    curl -s -o /dev/null -w '%{http_code}\n' -X "$method" "$(api "$i")$path" \
      -H Accept:application/json "$@" > "$OUT/$i.code" &
  done
  wait
}

# ══════════════════════════════════════════════════════════════════════
echo "=== 1. Same payment result delivered to every server at once ($ROUNDS orders) ==="
# The gateway retries callbacks, and the status poll and sweeper can ask at
# the same moment. Each paid order must still run exactly one check.
for r in $(seq 1 "$ROUNDS"); do
  INV="RACE$RANDOM$RANDOM"
  tinker "App\Models\VerificationOrder::create(['user_id'=>$UID_,'invoice_no'=>'$INV','kind'=>'search','amount_mmk'=>5000,'payload'=>['university_id'=>4,'graduate_name'=>'Race Archive $r','father_name'=>'U Race','degree'=>'B.E','graduation_year'=>2005,'notes'=>null],'status'=>'pending']); echo 'ok';" >/dev/null
  D=$(tinker "echo App\Support\Octoverse::encrypt(['merchantID'=>'$MID','invoiceNo'=>'$INV','reqAmount'=>'5000.00','status'=>'SUCCESS','respCode'=>'0000','respMsg'=>'Success','currencyCode'=>'MMK']);")
  burst POST /billing/octoverse/callback -H 'Content-Type: application/json' -d "{\"respCode\":\"0000\",\"data\":\"$D\"}"
done
check "one check per paid order"               "$ROUNDS" "$(nlogs)"
check "every order marked paid"                "$ROUNDS" \
  "$(tinker "echo App\Models\VerificationOrder::where('user_id',$UID_)->where('status','paid')->whereNotNull('verification_log_id')->count();")"

# ══════════════════════════════════════════════════════════════════════
echo "=== 2. Rejecting one archive request from several tabs at once ==="
LOGS=$(tinker "echo App\Models\VerificationLog::where('verifier_email','$EMAIL')->where('status','pending')->pluck('id')->implode(' ');")
multi=0
for id in $LOGS; do
  burst POST "/verification-logs/$id/resolve" -H "Authorization: Bearer $ATOK" -H 'Content-Type: application/json' -d '{"action":"reject","notes":"race"}'
  [ "$(count200 200)" -ne 1 ] && multi=$((multi+1))
done
check "each request decided exactly once"      0 "$multi"

cleanup
rm -rf "$OUT"
echo
echo "RESULT: $pass passed, $fail failed"
[ "$fail" -eq 0 ]
