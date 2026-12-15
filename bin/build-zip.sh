#!/usr/bin/env bash
# Build the WordPress.org package: dist/<slug>.zip with a single <slug>/ folder inside.
set -euo pipefail

SLUG="chargx-payment-gateway-for-woocommerce"
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
MAIN="$ROOT/chargx-woocommerce-gateway.php"

header="$(sed -nE 's/^ \* Version: *([0-9.]+).*/\1/p' "$MAIN")"
constant="$(sed -nE "s/.*'CHARGX_WC_VERSION', '([0-9.]+)'.*/\1/p" "$MAIN")"
stable="$(sed -nE 's/^Stable tag: *([0-9.]+).*/\1/p' "$ROOT/readme.txt")"
if [ -z "$header" ] || [ "$header" != "$constant" ] || [ "$header" != "$stable" ]; then
  echo "Version mismatch: header=$header constant=$constant readme=$stable" >&2
  exit 1
fi

TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT
rsync -a --exclude-from="$ROOT/.distignore" "$ROOT/" "$TMP/$SLUG/"
mkdir -p "$ROOT/dist"
rm -f "$ROOT/dist/$SLUG.zip"
(cd "$TMP" && zip -qrX "$ROOT/dist/$SLUG.zip" "$SLUG")
echo "dist/$SLUG.zip ($header)"
