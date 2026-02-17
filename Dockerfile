FROM php:8.2-apache

# Enable Apache rewrite module
RUN a2enmod rewrite

# Install PHP extensions for DB access
RUN docker-php-ext-install mysqli pdo pdo_mysql

# Allow .htaccess overrides
RUN sed -ri -e 's/AllowOverride None/AllowOverride All/g' \
    /etc/apache2/apache2.conf

# Ensure DirectoryIndex includes index.php
RUN echo "DirectoryIndex index.php index.html" \
    > /etc/apache2/conf-available/directoryindex.conf \
    && a2enconf directoryindex

# Copy project files into document root
COPY . /var/www/html/

# Set correct ownership and permissions
RUN chown -R www-data:www-data /var/www/html \
    && chmod -R 755 /var/www/html

# Railway/Render dynamically assign PORT; default to 80
EXPOSE 80

# Use PORT env var if provided (Railway), otherwise default Apache 80
RUN echo '#!/bin/bash\n\
if [ -n "$PORT" ] && [ "$PORT" != "80" ]; then\n\
  sed -i "s/Listen 80/Listen $PORT/" /etc/apache2/ports.conf;\n\
  sed -i "s/:80/:$PORT/" /etc/apache2/sites-available/000-default.conf;\n\
fi\n\
exec apache2-foreground' > /usr/local/bin/start.sh \
    && chmod +x /usr/local/bin/start.sh

CMD ["start.sh"]
