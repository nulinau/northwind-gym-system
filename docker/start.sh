#!/bin/sh
PORT="${PORT:-8080}"
sed -i "s/^Listen .*/Listen ${PORT}/" /etc/apache2/ports.conf
sed -i "s/<VirtualHost \*:[0-9]*>/<VirtualHost *:${PORT}>/" /etc/apache2/sites-available/000-default.conf
mkdir -p /run/mysqld && chown mysql:mysql /run/mysqld
mysqld_safe --user=mysql >/dev/null 2>&1 &
for i in $(seq 1 30); do mysqladmin ping >/dev/null 2>&1 && break; sleep 1; done
if ! mysql -e "USE gym_db; SELECT 1 FROM admins LIMIT 1" >/dev/null 2>&1; then
  if [ -f /var/www/html/docker/gym_db.sql ]; then
    mysql -e "CREATE DATABASE IF NOT EXISTS gym_db CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
    mysql gym_db < /var/www/html/docker/gym_db.sql
  else
    mysql < /var/www/html/database.sql
    mysql gym_db < /var/www/html/docker/seed.sql
  fi
  mysql -e "CREATE USER IF NOT EXISTS 'gym'@'127.0.0.1' IDENTIFIED BY 'gym'; GRANT ALL ON gym_db.* TO 'gym'@'127.0.0.1'; FLUSH PRIVILEGES;"
  echo "Database ready"
fi
exec apache2-foreground
