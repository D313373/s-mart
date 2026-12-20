FROM php:8.3-apache
RUN docker-php-ext-install pdo_mysql \
 && a2enmod rewrite headers \
 && sed -ri 's#AllowOverride None#AllowOverride All#' /etc/apache2/apache2.conf
COPY api/ /var/www/html/
RUN rm -rf /var/www/html/schema.sql /var/www/html/integrations/hostinger/tests /var/www/html/integrations/hostinger/*.sql
COPY docker/api-entrypoint.sh /usr/local/bin/api-entrypoint.sh
RUN chmod +x /usr/local/bin/api-entrypoint.sh \
 && mkdir -p /var/www/private /var/www/html/ebay/marketplace-deletion/queue/pending /var/www/html/ebay/marketplace-deletion/queue/done /var/www/html/uploads \
 && chown -R www-data:www-data /var/www/private /var/www/html/ebay/marketplace-deletion/queue /var/www/html/uploads
ENTRYPOINT ["/usr/local/bin/api-entrypoint.sh"]
CMD ["apache2-foreground"]
