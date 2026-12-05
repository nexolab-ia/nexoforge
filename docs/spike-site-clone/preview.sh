#!/usr/bin/env bash
# Throwaway: fetch the rendered proposal preview (new page: confirmation POST, then single-use preview URL) as admin.
# usage: preview.sh <proposal_id> <out.html>   (admin/admin of the LOCAL stack only)
set -euo pipefail
id="$1"; out="$2"; jar=$(mktemp); base=http://localhost:8088
curl -s -c "$jar" -b "$jar" -o /dev/null -H 'Cookie: wordpress_test_cookie=WP%20Cookie%20check' -d "log=admin&pwd=admin&wp-submit=Log+In&redirect_to=$base/wp-admin/" $base/wp-login.php
nonce=$(curl -s -b "$jar" -c "$jar" "$base/wp-admin/admin-post.php?action=nexoforge_preview&proposal=$id" | grep -o 'id="_wpnonce" name="_wpnonce" value="[a-z0-9]*"' | grep -o 'value="[a-z0-9]*"' | cut -d'"' -f2)
curl -s -L -b "$jar" -c "$jar" -o "$out" -w "preview http=%{http_code} bytes=%{size_download}\n" -d "action=nexoforge_preview&proposal=$id&_wpnonce=$nonce" $base/wp-admin/admin-post.php
rm -f "$jar"
