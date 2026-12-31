#!/bin/bash
# prosper202-finish <domain> <email>: HTTPS for the site, then the owner's link.
set -euo pipefail

SITE=/var/www/prosper202
domain=${1:-} email=${2:-}
if [[ ! $domain =~ ^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$ ]] || [[ ! $email =~ ^[^[:space:]@-][^[:space:]@]*@[^[:space:]@]+$ ]]; then
    echo "Usage: prosper202-finish track.example.com you@example.com" >&2
    echo "Point the domain at this server first. The email address is for Let's Encrypt." >&2
    exit 2
fi
if [ ! -e "$SITE/202-config.php" ]; then
    echo "The install has not finished. Run: /opt/prosper202-setup/setup.sh site" >&2
    exit 1
fi
sed -i "s/^\( *server_name \).*;/\1$domain;/" /etc/nginx/sites-available/prosper202
nginx -t
systemctl reload nginx
certbot --nginx --non-interactive --agree-tos --redirect -m "$email" -d "$domain"
php "$SITE/bin/p202-install" invite --url="https://$domain"
echo "Open that link to create your account. It works once."
