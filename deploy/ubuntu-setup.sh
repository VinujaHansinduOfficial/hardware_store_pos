#!/usr/bin/env bash
set -euo pipefail

# Ubuntu 22.04 / 24.04 LTS Cloud VPS Provisioning Script for Hardware Store POS
# Usage: sudo bash deploy/ubuntu-setup.sh pos.yourdomain.com

DOMAIN="${1:-pos.yourdomain.com}"
APP_DIR="/var/www/hardware-pos"

echo "=== 1. Installing Nginx, PHP 8.2-FPM, MySQL 8, Certbot ==="
apt-get update
apt-get install -y nginx mysql-server php8.2-fpm php8.2-mysql php8.2-mbstring php8.2-xml php8.2-curl php8.2-zip certbot python3-certbot-nginx ufw git

echo "=== 2. Configuring Firewall (UFW) ==="
ufw allow OpenSSH
ufw allow 'Nginx Full'
ufw --force enable

echo "=== 3. Preparing Application Directory & Permissions ==="
mkdir -p "${APP_DIR}/storage/backups"
chown -R www-data:www-data "${APP_DIR}"
chmod -R 750 "${APP_DIR}/storage"

echo "=== 4. Installing Nginx Virtual Host ==="
sed "s/pos.yourdomain.com/${DOMAIN}/g" "${APP_DIR}/deploy/nginx-hardware-pos.conf" > "/etc/nginx/sites-available/hardware-pos"
ln -sf /etc/nginx/sites-available/hardware-pos /etc/nginx/sites-enabled/hardware-pos
rm -f /etc/nginx/sites-enabled/default
nginx -t && systemctl reload nginx

echo "=== 5. Registering Nightly Encrypted Database Backup Cron (2:00 AM) ==="
CRON_LINE="0 2 * * * www-data /usr/bin/php ${APP_DIR}/cli/run_backup.php >> /var/log/hwpos-backup.log 2>&1"
echo "${CRON_LINE}" > /etc/cron.d/hardware-pos-backup
chmod 644 /etc/cron.d/hardware-pos-backup

echo "=== Done! Next steps ==="
echo "1. Copy ${APP_DIR}/deploy/.env.example to ${APP_DIR}/.env and set DB_PASS & BACKUP_ENCRYPTION_KEY"
echo "2. Run: php ${APP_DIR}/database/migrate.php"
echo "3. Enable HTTPS: certbot --nginx -d ${DOMAIN}"
