FROM php:8.2-apache

# Enable Apache modules required by .htaccess
RUN a2enmod rewrite headers

# Configure Apache Directory AllowOverride
RUN sed -i 's/AllowOverride None/AllowOverride All/g' /etc/apache2/apache2.conf

# Production PHP logging & upload configuration
RUN { \
    echo "display_errors = Off"; \
    echo "log_errors = On"; \
    echo "error_log = /dev/stderr"; \
    echo "upload_max_filesize = 16M"; \
    echo "post_max_size = 20M"; \
} > /usr/local/etc/php/conf.d/pet_shop.ini

WORKDIR /var/www/html

# Copy application source into Apache web root
COPY pet_shop/ /var/www/html/

# Copy entrypoint to bind Apache to Render's dynamic $PORT
COPY docker-entrypoint.sh /usr/local/bin/docker-entrypoint.sh
RUN sed -i 's/\r$//' /usr/local/bin/docker-entrypoint.sh && \
    chmod +x /usr/local/bin/docker-entrypoint.sh && \
    chown -R www-data:www-data /var/www/html/uploads /var/www/html/about.html /var/www/html/privacy_policy.html && \
    chmod -R 775 /var/www/html/uploads

EXPOSE 80

ENTRYPOINT ["/usr/local/bin/docker-entrypoint.sh"]
