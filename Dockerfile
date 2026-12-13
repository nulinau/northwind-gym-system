FROM php:8.3-apache
RUN apt-get update && apt-get install -y --no-install-recommends mariadb-server git \
 && rm -rf /var/lib/apt/lists/* \
 && docker-php-ext-install pdo_mysql mysqli \
 && a2enmod rewrite headers \
 && sed -i 's/AllowOverride None/AllowOverride All/' /etc/apache2/apache2.conf
ENV TZ=Asia/Kuala_Lumpur
# Shared code (assets, includes, uploads, database.sql) from the team repo
RUN git clone --depth 1 https://github.com/FongYoshi/gym_management_system /tmp/src \
 && cp -r /tmp/src/gym_system/. /var/www/html/ && rm -rf /tmp/src
# This repo's files (hosting config) override the team copy
COPY . /var/www/html/
RUN for d in config includes uploads/trainers docker; do echo "Require all denied" > /var/www/html/$d/.htaccess; done \
 && chown -R www-data:www-data /var/www/html/uploads && chmod +x /var/www/html/docker/start.sh
CMD ["/var/www/html/docker/start.sh"]
