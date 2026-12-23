#!/usr/bin/env bash
# Deploy backend Lead API (folder backend/) — dipanggil GitHub Actions lewat SSH.
#
# Pasang di server sebagai /root/ci-deploy-academy-api.sh (chmod 700), lalu daftarkan
# kunci GitHub Actions di /root/.ssh/authorized_keys dengan forced command:
#
#   command="/root/ci-deploy-academy-api.sh",no-port-forwarding,no-X11-forwarding,no-agent-forwarding,no-pty ssh-ed25519 AAAA... github-actions-academy-api
#
# Kunci itu hanya bisa menjalankan skrip ini. Perintah yang dikirim klien (SSH_ORIGINAL_COMMAND)
# hanya dibaca sebagai nama aksi:
#   deploy  (bawaan) tarik kode, lewati bila backend/ tidak berubah
#   force   tarik kode dan jalankan semua langkah walau backend/ tidak berubah
#   status  tampilkan commit yang sedang berjalan
#
# Log: /var/log/ci-deploy-academy-api.log
set -Eeuo pipefail

REPO=/var/www/pitcar-academy-lp
APP="$REPO/backend"
WORKER=pitcar-worker
LOG=/var/log/ci-deploy-academy-api.log
LOCK=/var/lock/ci-deploy-academy-api.lock
export COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_NO_INTERACTION=1

ACTION="${SSH_ORIGINAL_COMMAND:-${1:-deploy}}"
case "$ACTION" in
  deploy|force|status) ;;
  *) echo "Aksi tidak dikenal: $ACTION (pakai deploy, force, atau status)"; exit 2 ;;
esac

exec > >(tee -a "$LOG") 2>&1
echo "=== $(date '+%F %T') aksi=$ACTION"

exec 9>"$LOCK"
flock -w 600 9 || { echo "!!! Deploy lain masih berjalan lebih dari 10 menit"; exit 1; }

cd "$REPO"
if [ "$ACTION" = status ]; then
  git log -1 --format='%h %s (%cd)' --date=iso
  exit 0
fi

OLD=$(git rev-parse HEAD)
git fetch --quiet
git merge --ff-only --quiet '@{u}' || { echo "!!! Kode di server tidak bisa fast-forward (ada perubahan lokal?)"; exit 1; }
NEW=$(git rev-parse HEAD)
echo "Kode: ${OLD:0:7} -> ${NEW:0:7}"

if [ "$ACTION" = deploy ] && git diff --quiet "$OLD" "$NEW" -- backend/; then
  echo "backend/ tidak berubah, tidak ada yang perlu dideploy."
  exit 0
fi

cd "$APP"
if ! composer install --no-dev --optimize-autoloader --no-progress; then
  echo "!!! GAGAL di composer install, kode dikembalikan ke ${OLD:0:7}"
  cd "$REPO" && git reset --hard --quiet "$OLD"
  cd "$APP" && composer install --no-dev --optimize-autoloader --no-progress || true
  exit 1
fi

php artisan migrate --force || { echo "!!! GAGAL di migrate"; exit 1; }
php artisan config:cache
php artisan route:cache
php artisan view:cache

# Artisan berjalan sebagai root; kembalikan pemilik supaya PHP-FPM (www-data) tetap bisa menulis log dan cache.
chown -R www-data:www-data storage bootstrap/cache

systemctl restart "$WORKER"
systemctl is-active --quiet "$WORKER" || { echo "!!! $WORKER tidak aktif setelah restart"; exit 1; }

echo "Selesai: backend di ${NEW:0:7}"
