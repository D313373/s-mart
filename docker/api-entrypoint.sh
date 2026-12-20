#!/bin/sh
set -eu
: "${SMART_API_TOKEN:?SMART_API_TOKEN is required}" "${DB_NAME:?}" "${DB_USER:?}" "${DB_PASSWORD:?}"
php -r '
$c=["host"=>getenv("DB_HOST")?:"db","database"=>getenv("DB_NAME"),"user"=>getenv("DB_USER"),"password"=>getenv("DB_PASSWORD")];
file_put_contents("/var/www/private/smart-db.php","<?php\nreturn ".var_export($c,true).";\n");
file_put_contents("/var/www/html/mcp/mcp-config.php","<?php\nreturn ".var_export(["MCP_AUTH_TOKEN"=>getenv("SMART_API_TOKEN")],true).";\n");
'
chown www-data:www-data /var/www/private/smart-db.php /var/www/html/mcp/mcp-config.php
chmod 600 /var/www/private/smart-db.php /var/www/html/mcp/mcp-config.php
Q=/var/www/html/ebay/marketplace-deletion/queue
mkdir -p "$Q/pending" "$Q/done"
printf 'Require all denied\n' > "$Q/.htaccess"
chown -R www-data:www-data "$Q"
exec "$@"
