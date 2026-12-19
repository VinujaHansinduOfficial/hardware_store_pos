# Ubuntu VPS Cloud Deployment Guide — Hardware Store POS

## Requirements
- Ubuntu 22.04 LTS or 24.04 LTS VPS (2 GB+ RAM recommended)
- Domain pointed to your VPS IP (e.g. `pos.yourdomain.com`)

## Quick Deploy
1. Clone the repository into `/var/www/hardware-pos`:
   ```bash
   sudo git clone https://github.com/VinujaHansinduOfficial/hardware_store_pos.git /var/www/hardware-pos
   ```
2. Run the automated provisioning script:
   ```bash
   sudo bash /var/www/hardware-pos/deploy/ubuntu-setup.sh pos.yourdomain.com
   ```
3. Create the MySQL 8 database and application user:
   ```sql
   CREATE DATABASE hardware_store_pos CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
   CREATE USER 'hwpos_app'@'127.0.0.1' IDENTIFIED BY 'STRONG_PASSWORD';
   GRANT ALL PRIVILEGES ON hardware_store_pos.* TO 'hwpos_app'@'127.0.0.1';
   FLUSH PRIVILEGES;
   ```
4. Configure environment variables:
   ```bash
   cp /var/www/hardware-pos/deploy/.env.example /var/www/hardware-pos/.env
   nano /var/www/hardware-pos/.env
   ```
5. Initialize schema & seed data:
   ```bash
   sudo -u www-data php /var/www/hardware-pos/database/migrate.php
   ```
6. Provision SSL certificate (Let's Encrypt):
   ```bash
   sudo certbot --nginx -d pos.yourdomain.com
   ```
7. Verify nightly encrypted backups:
   ```bash
   sudo -u www-data php /var/www/hardware-pos/cli/run_backup.php
   ```
