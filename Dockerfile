FROM php:8.3-apache
RUN docker-php-ext-install pdo_mysql mysqli \
 && a2enmod rewrite headers \
 && sed -i 's/AllowOverride None/AllowOverride All/' /etc/apache2/apache2.conf
ENV TZ=Asia/Kuala_Lumpur
COPY . /var/www/html/
RUN chown -R www-data:www-data /var/www/html/uploads && chmod +x /var/www/html/docker/start.sh
CMD ["/var/www/html/docker/start.sh"]
