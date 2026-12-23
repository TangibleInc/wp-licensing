#!/usr/bin/env bash
# Structural rules for everything that ships (src/). Run with `composer check`.
set -uo pipefail
cd "$(dirname "$0")/../.."
fail=0
report() { echo "FAIL: $1"; shift; printf '  %s\n' "$@"; fail=1; }

# 1. One place talks to tangible.one, so there is one place to review what leaves the site.
hits=$(grep -rnE '\b(wp_remote_(get|post|request|head)|wp_safe_remote_[a-z_]+|curl_[a-z_]+|download_url|fsockopen|stream_socket_client)\s*\(' src --include='*.php' | grep -v '^src/Client.php:' || true)
[ -n "$hits" ] && report "remote calls outside src/Client.php" "$hits"

# 2. TLS is always verified: nothing may touch the switch.
hits=$(grep -rniE 'sslverify|ssl_verify' src --include='*.php' || true)
[ -n "$hits" ] && report "TLS verification is never configurable" "$hits"

# 3. No dependency on another package: they are joined through hooks only.
hits=$(grep -rnE 'Tangible\\+(Onboarder|Connect)' src --include='*.php' || true)
[ -n "$hits" ] && report "another package's classes used in src/" "$hits"

# 4. Every PHP file refuses direct access.
while IFS= read -r f; do
  grep -qE "defined\(\s*'ABSPATH'\s*\)\s*\|\|\s*exit;" "$f" || report "no ABSPATH guard" "$f"
done < <(find src -name '*.php')

# 5. Classes only, and no hooks at file scope: register() adds them, from the copy that wins.
hits=$(grep -rnE '^(function|const|define|add_action|add_filter|register_activation_hook|register_deactivation_hook)\b' src --include='*.php' || true)
[ -n "$hits" ] && report "functions, constants or hooks outside a class in src/" "$hits"

# 6. One literal text domain, so strings can be extracted and aliased.
hits=$(grep -rnE "\b(__|_e|_x|_n|_nx|_ex|esc_html__|esc_html_e|esc_html_x|esc_attr__|esc_attr_e|esc_attr_x)\s*\(" src --include='*.php' | grep -v "'tangible-licensing'" || true)
[ -n "$hits" ] && report "gettext call without the literal 'tangible-licensing' domain (keep each call on one line)" "$hits"

# 7. No real-looking license key anywhere in the repo.
hits=$(grep -rnE '\b[A-Z0-9]{4}(-[A-Z0-9]{4}){3,}\b' src tests README.md docs | grep -vE 'XXXX-XXXX|TEST-' || true)
[ -n "$hits" ] && report "something that looks like a license key" "$hits"

# 8. PHP syntax.
while IFS= read -r f; do
  php -l "$f" >/dev/null 2>&1 || report "syntax error" "$f"
done < <(find src tests/phpunit -name '*.php')

[ $fail -eq 0 ] && echo "Structure checks passed."
exit $fail
