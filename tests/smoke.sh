#!/usr/bin/env bash
# Black-box smoke + security test against a running stack (DEMO=true, so the demo accounts exist).
#   BASE_URL=http://localhost:8080 tests/smoke.sh
# Run it against a fresh database (docker compose down -v): the rate-limit checks use up allowances.
set -u
BASE="${BASE_URL:-http://localhost:8080}"
DEMO_PW="${DEMO_PASSWORD:-demo12345}"
TMP="$(mktemp -d)"; trap 'rm -rf "$TMP"' EXIT
pass=0; fail=0

ok()   { pass=$((pass+1)); printf '  ok    %s\n' "$1"; }
bad()  { fail=$((fail+1)); printf '  FAIL  %s\n' "$1"; }
check() { # description, expected, actual
  if [ "$2" = "$3" ]; then ok "$1"; else bad "$1 (expected $2, got $3)"; fi
}
code()  { curl -s -o /dev/null -w '%{http_code}' "$@"; }
token() { # jar -> CSRF token of a page rendered for that session
  curl -s -c "$1" -b "$1" "$BASE/forgot_password.php" | sed -n 's/.*name="csrf-token" content="\([^"]*\)".*/\1/p' | head -1
}
api() { # jar token path [curl args...] -> prints "status body"
  local jar="$1" tok="$2" path="$3"; shift 3
  curl -s -c "$jar" -b "$jar" -H "X-CSRF-Token: $tok" -w ' %{http_code}' "$BASE/$path" "$@"
}
fresh_login() { # email password role [ip-less] -> "status"; uses a brand-new session every call
  local jar="$TMP/j$RANDOM$RANDOM"; local t; t="$(token "$jar")"
  api "$jar" "$t" api/login.php -d "role=$3" --data-urlencode "email=$1" --data-urlencode "password=$2" | awk '{print $NF}'
}

sign_in() { # jar email password role -> status; the jar keeps the session
  local t; t="$(token "$1")"
  api "$1" "$t" api/login.php -d "role=$4" --data-urlencode "email=$2" --data-urlencode "password=$3" | awk '{print $NF}'
}
otp() { # jar token role purpose email -> the code (DEMO=true returns it)
  api "$1" "$2" api/otp.php -d "role=$3" -d "purpose=$4" --data-urlencode "email=$5" | sed -n 's/.*"demo_otp":"\([0-9]*\)".*/\1/p'
}
sign_up() { # role email phone [curl args...] -> status
  local jar="$TMP/s$RANDOM$RANDOM" t code role="$1" email="$2" phone="$3"; shift 3
  t="$(token "$jar")"; code="$(otp "$jar" "$t" "$role" reg "$email")"
  api "$jar" "$t" api/register.php -d "role=$role" -d fname=Test -d lname=Person --data-urlencode "email=$email" \
    --data-urlencode "phoneno=$phone" --data-urlencode "password=$DEMO_PW" -d "otp=$code" "$@" | awk '{print $NF}'
}
page()    { curl -s -o /dev/null -w '%{http_code}' -b "$1" "$BASE/app/profile.php"; } # 200 signed in, 302 not
pending() { curl -s -b "$1" "$BASE/app/staff.php" | sed -n "s/.*data-id=\"\([0-9]*\)\".*$2.*/\1/p" | head -1; } # jar role -> id
staff()   { api "$1" "$(token "$1")" api/staff.php -d "action=$2" -d "role=$3" -d "id=$4" | tail -1 | awk '{print $NF}'; }

echo "== availability"
check "admin login page loads" 200 "$(code "$BASE/admin/")"
check "landing page loads"     200 "$(code "$BASE/index.php")"

echo "== files that must not be served"
for p in .env .git/config Dockerfile docker-compose.yml docker-compose.prod.yml .github/workflows/ci.yml database/schema.sql database/seed.php email/phpmailer/src/PHPMailer.php docker/php.ini README.md; do
  c="$(code "$BASE/$p")"; case "$c" in 403|404) ok "/$p -> $c";; *) bad "/$p -> $c (should be 403/404)";; esac
done
c="$(code "$BASE/includes/")"; case "$c" in 403|404) ok "directory listing off (/includes/ -> $c)";; *) bad "/includes/ -> $c";; esac

echo "== response headers"
H="$(curl -s -D - -o /dev/null "$BASE/admin/")"
for h in 'x-content-type-options: nosniff' 'x-frame-options: DENY' 'referrer-policy:' 'content-security-policy:' 'permissions-policy:'; do
  echo "$H" | grep -qi "^$h" && ok "header $h" || bad "missing header $h"
done
echo "$H" | grep -qi '^server: Apache/' && bad "Server header leaks version" || ok "Server header hides version"
echo "$H" | grep -qi '^x-powered-by' && bad "X-Powered-By leaks PHP" || ok "no X-Powered-By"
echo "$H" | grep -i '^set-cookie: SMSSESSID' | grep -qi 'httponly' && ok "session cookie is HttpOnly" || bad "session cookie not HttpOnly"
echo "$H" | grep -i '^set-cookie: SMSSESSID' | grep -qi 'samesite=lax' && ok "session cookie is SameSite=Lax" || bad "session cookie lacks SameSite"

echo "== API guards"
check "POST without CSRF token is refused" 403 "$(code -X POST "$BASE/api/login.php" -d 'role=admin&email=a@b.c&password=x')"
check "GET on an API endpoint is refused"  405 "$(code "$BASE/api/login.php")"
J="$TMP/anon"; T="$(token "$J")"
check "unauthenticated attendance call -> 401" 401 "$(api "$J" "$T" api/attendance.php -d 'course_id=1' | awk '{print $NF}')"

echo "== login"
check "demo admin can sign in" 200 "$(fresh_login admin@demo.local "$DEMO_PW" admin)"
check "wrong password -> 401"  401 "$(fresh_login teacher.cs1@demo.local wrong-password teacher)"

echo "== authorization (student must not manage students)"
J="$TMP/stu"; T="$(token "$J")"
api "$J" "$T" api/login.php -d role=student --data-urlencode email=student.cs1@demo.local --data-urlencode "password=$DEMO_PW" >/dev/null
check "student calling the student-admin API -> 403" 403 "$(api "$J" "$T" api/student.php -d action=delete -d id=1 | awk '{print $NF}')"
check "student calling the admin API -> 403"          403 "$(api "$J" "$T" api/admin.php -d action=new_code | awk '{print $NF}')"

echo "== teacher and HOD sign-ups wait for approval"
sign_in "$TMP/hod_cs" hod.cs@demo.local "$DEMO_PW" hod >/dev/null
sign_in "$TMP/hod_it" hod.it@demo.local "$DEMO_PW" hod >/dev/null
sign_in "$TMP/head" principal@demo.local "$DEMO_PW" principal >/dev/null
check "teacher can sign up" 200 "$(sign_up teacher new.teacher@example.com '+91 8000000001' -d department=1)"   # 1 = Computer Science
check "a pending teacher cannot sign in" 403 "$(fresh_login new.teacher@example.com "$DEMO_PW" teacher)"
id="$(pending "$TMP/hod_cs" teacher)"
check "an HOD of another department cannot approve" 403 "$(staff "$TMP/hod_it" approve teacher "$id")"
check "the HOD of the department approves" 200 "$(staff "$TMP/hod_cs" approve teacher "$id")"
check "an approved teacher can sign in" 200 "$(fresh_login new.teacher@example.com "$DEMO_PW" teacher)"
check "HOD can sign up" 200 "$(sign_up hod new.hod@example.com '+91 8000000002' -d department=4 -d report_to=1)"  # 4 = Mechanical, no HOD
check "a pending HOD cannot sign in" 403 "$(fresh_login new.hod@example.com "$DEMO_PW" hod)"
check "a teacher cannot join under a pending HOD" 400 "$(sign_up teacher early.teacher@example.com '+91 8000000005' -d department=4)"
id="$(pending "$TMP/head" hod)"
check "an HOD cannot approve an HOD" 403 "$(staff "$TMP/hod_cs" approve hod "$id")"
check "a principal approves" 200 "$(staff "$TMP/head" approve hod "$id")"

echo "== a principal code works once"
check "first use"  200 "$(sign_up principal first.principal@example.com '+91 8000000003' -d code=DEMO-PRINCIPAL)"
check "second use" 400 "$(sign_up principal second.principal@example.com '+91 8000000004' -d code=DEMO-PRINCIPAL)"

echo "== a new password ends the other sessions"
who=teacher.cs2@demo.local; A="$TMP/a"; B="$TMP/b"
sign_in "$A" "$who" "$DEMO_PW" teacher >/dev/null; sign_in "$B" "$who" "$DEMO_PW" teacher >/dev/null
check "change password" 200 "$(api "$A" "$(token "$A")" api/profile.php -d action=change_password --data-urlencode "current=$DEMO_PW" -d password=changed-pass-1 | awk '{print $NF}')"
check "the person who changed it stays signed in" 200 "$(page "$A")"
check "the other session is signed out" 302 "$(page "$B")"
J="$TMP/reset"; T="$(token "$J")"; C="$(otp "$J" "$T" teacher forgot "$who")"
check "reset by emailed code" 200 "$(api "$J" "$T" api/reset_password.php -d role=teacher --data-urlencode "email=$who" -d "otp=$C" -d password=changed-pass-2 | awk '{print $NF}')"
check "a reset ends the open session" 302 "$(page "$A")"

echo "== reports keep students who moved on"
report() { curl -s -b "$1" "$BASE/app/export.php?type=$2&course=7"; }   # 7 = EC301, a class of 6
A="$TMP/adm"; sign_in "$A" admin@demo.local "$DEMO_PW" admin >/dev/null
check "move one student to the next semester" 200 "$(api "$A" "$(token "$A")" api/student.php -d action=save -d id=15 -d first_name=Ananya -d last_name=Das \
  -d email=student.ec1@demo.local --data-urlencode 'phone=+91 9800007015' -d department_id=3 -d semester=4 | awk '{print $NF}')"
for r in results attendance; do check "$r report still lists all 6 students once" "6 1" "$(report "$A" $r | awk '/^2024EC/{n++} /Ananya/{a++} END{print n+0, a+0}')"; done
totals() { curl -s -b "$A" "$BASE/app/reports.php?type=attendance&course=7" | sed 's/<div class="stat">/\n&/g' | sed -n 's/.*stat-value">\([^<]*\)<.*\(Sessions held\|Average attendance\).*/\1/p' | paste -sd' '; } # sessions, average
before="$(totals)"
api "$A" "$(token "$A")" api/student.php -d action=save -d first_name=New -d last_name=Classmate -d email=new.classmate@example.com \
  --data-urlencode 'phone=+91 8000000006' -d department_id=3 -d semester=3 >/dev/null
check "a new classmate without sessions leaves the totals alone" "$before" "$(totals)"
id="$(curl -s -b "$A" "$BASE/app/attendance.php?course=7" | sed -n 's/.*name="records\[\([0-9]*\)\]".*/\1/p' | tail -1)"
api "$A" "$(token "$A")" api/attendance.php -d course_id=7 -d "date=$(TZ=Asia/Kolkata date +%F)" -d "records[$id]=P" -g >/dev/null
check "a day only the new class attended counts as a session" "$((${before%% *} + 1))" "$(totals | cut -d' ' -f1)"
check "another department cannot read the report" "Course not found" "$(report "$TMP/hod_it" results)"

echo "== inactive students cannot sign in"
S="$TMP/ec1"; sign_in "$S" student.ec1@demo.local "$DEMO_PW" student >/dev/null
set_status() { api "$A" "$(token "$A")" api/student.php -d action=save -d id=15 -d first_name=Ananya -d last_name=Das -d email=student.ec1@demo.local \
  --data-urlencode 'phone=+91 9800007015' -d department_id=3 -d semester=4 -d "status=$1" >/dev/null; }
check "an active student is signed in" 200 "$(page "$S")"
set_status inactive
check "making the student inactive ends the open session" 302 "$(page "$S")"
check "an inactive student is refused" 403 "$(fresh_login student.ec1@demo.local "$DEMO_PW" student)"
set_status graduated
check "a graduated student can still sign in" 200 "$(fresh_login student.ec1@demo.local "$DEMO_PW" student)"

echo "== email case does not matter"
check "capitals in the email still sign in" 200 "$(fresh_login Student.CS2@Demo.Local "$DEMO_PW" student)"

echo "== brute-force lockout survives a new session each time"
victim=hod.cs@demo.local; last=0
for i in 1 2 3 4 5 6; do last="$(fresh_login "$victim" "guess-$i" hod)"; done
check "6th wrong attempt (fresh session every time) is rate limited" 429 "$last"
check "even the right password is refused while locked" 429 "$(fresh_login "$victim" "$DEMO_PW" hod)"
check "another account from the same address still works" 200 "$(fresh_login admin@demo.local "$DEMO_PW" admin)"

echo "== OTP mail flood is capped per address"
last=0
for i in 1 2 3 4 5 6; do
  J="$TMP/o$i"; T="$(token "$J")"
  last="$(api "$J" "$T" api/otp.php -d role=teacher -d purpose=reg --data-urlencode email=flood@example.com | awk '{print $NF}')"
done
check "6th OTP request for one address -> 429" 429 "$last"

echo "== probing for registered emails is capped"
J="$TMP/probe"; T="$(token "$J")"; last=0
for i in $(seq 1 121); do last="$(api "$J" "$T" api/check.php -d field=email -d "value=probe$i@example.com" | awk '{print $NF}')"; done
check "121st check from one address -> 429" 429 "$last"

echo
echo "passed: $pass, failed: $fail"
[ "$fail" -eq 0 ]
