# PHP + Apache web container for the dev store.
# The version comes from the active lane in dev/versions/ (see setup.sh).
ARG PHP_VERSION=8.3
FROM php:${PHP_VERSION}-apache

RUN apt-get update && apt-get install -y --no-install-recommends \
        git \
        unzip \
        default-mysql-client \
        libcurl4-openssl-dev \
        libfreetype6-dev \
        libicu-dev \
        libjpeg62-turbo-dev \
        libonig-dev \
        libpng-dev \
        libsodium-dev \
        libxml2-dev \
        libxslt1-dev \
        libzip-dev \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j"$(nproc)" \
        bcmath \
        ftp \
        gd \
        intl \
        opcache \
        pdo_mysql \
        soap \
        sockets \
        xsl \
        zip \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

RUN { \
        echo "memory_limit = 2G"; \
        echo "max_execution_time = 1800"; \
        echo "realpath_cache_size = 10M"; \
        echo "realpath_cache_ttl = 7200"; \
    } > /usr/local/etc/php/conf.d/zz-magento.ini

# Serve the git-ignored Magento install at dev/magento/pub, with .htaccess
# support (Magento requires AllowOverride All + mod_rewrite).
ARG MAGENTO_DIR_NAME=magento
ENV APACHE_DOCUMENT_ROOT=/var/www/html/dev/${MAGENTO_DIR_NAME}/pub
RUN sed -ri 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' \
        /etc/apache2/sites-available/000-default.conf \
    && a2enmod rewrite headers \
    && printf '<Directory /var/www/html>\n    AllowOverride All\n    Require all granted\n</Directory>\n' \
        > /etc/apache2/conf-available/magento.conf \
    && a2enconf magento

# Match the host UID (passed by dev/setup.sh) so the bind-mounted repo
# stays writable by both the container (www-data) and the host user.
ARG HOST_UID=1000
RUN usermod -o -u "$HOST_UID" www-data \
    && mkdir -p /tmp/composer \
    && chown www-data:www-data /tmp/composer
