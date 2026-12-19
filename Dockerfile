# CBA System on Render (PHP 8.2 + Apache, talks to Render PostgreSQL)
FROM php:8.2-apache

# PHP extensions: Postgres + MySQL drivers, zip (for .docx import)
# GD (question/choice images): downscale on upload + re-encode for the PDF
# exports. libpng/libjpeg/libwebp are GD's image format dependencies.
RUN apt-get update && apt-get install -y libzip-dev libpq-dev \
    libpng-dev libjpeg62-turbo-dev libwebp-dev \
    && docker-php-ext-configure gd --with-jpeg --with-webp \
    && docker-php-ext-install pdo pdo_mysql pdo_pgsql zip gd \
    && rm -rf /var/lib/apt/lists/*

# PHP's default upload_max_filesize is 2 MB, which rejects big photos before
# the app ever sees them. Accept up to 8 MB per file (a question carries at most
# 5 images) and let the app compress each one down to its 2 MB storage target.
# post_max_size must cover all files in one POST; memory_limit covers GD
# decoding an 8 MB photo.
RUN { \
      echo 'upload_max_filesize = 8M'; \
      echo 'post_max_size = 48M'; \
      echo 'memory_limit = 512M'; \
    } > /usr/local/etc/php/conf.d/uploads.ini

# App lives at repo root (index.php beside this Dockerfile)
COPY . /var/www/html/
RUN chown -R www-data:www-data /var/www/html

EXPOSE 80

# Render injects $PORT — repoint Apache at it, then serve.
CMD sed -i "s/Listen 80/Listen $PORT/" /etc/apache2/ports.conf \
 && sed -i "s/:80>/:$PORT>/" /etc/apache2/sites-available/000-default.conf \
 && apache2-foreground
