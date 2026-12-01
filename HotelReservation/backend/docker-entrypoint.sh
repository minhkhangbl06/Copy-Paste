#!/bin/bash
set -e

echo "=== Đang kiểm tra kết nối CSDL MySQL ($DB_HOST:$DB_PORT) ==="
until php -r "try { new PDO('mysql:host=' . getenv('DB_HOST') . ';port=' . getenv('DB_PORT') . ';dbname=' . getenv('DB_DATABASE'), getenv('DB_USERNAME'), getenv('DB_PASSWORD')); exit(0); } catch (Exception \$e) { exit(1); }"; do
    echo "Đang chờ MySQL sẵn sàng..."
    sleep 2
done

echo "=== MySQL đã sẵn sàng kết nối! ==="

# Tạo APP_KEY nếu chưa có
if [ -z "$APP_KEY" ]; then
    echo "Khởi tạo APP_KEY..."
    php artisan key:generate --force
fi

echo "=== Chạy Migrations ==="
php artisan migrate --force

echo "=== Nạp Seed Data (DatabaseSeeder) ==="
php artisan db:seed --force

echo "=== Khởi chạy Laravel Development Server trên http://0.0.0.0:8000 ==="
exec php artisan serve --host=0.0.0.0 --port=8000
