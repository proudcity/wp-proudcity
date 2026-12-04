# syntax=docker/dockerfile:1
# Pinned to an exact patch release so the build can't pick up a stale floating
# tag. 8.4.28 = the 2026-11-19 security release. It fixes all 13 CVEs in the
# 8.3.37 pin it replaces (incl. CVE-2026-129496 timezone-cache RCE and the session
# RCEs CVE-2026-126714 / CVE-2026-115560 / CVE-2026-129481; pc-dev-issues#503)
# plus CVE-2026-129501. PHP 8.4 upgrade = #2984.
# Previous pins: 8.3.37 (#503), 8.3.36 (#418).
FROM php:8.4.28-apache-trixie

# known_hosts at /root/.ssh is needed during build for the composer install step,
# which runs as root with --mount=type=ssh and clones private repos over SSH.
RUN mkdir -p /root/.ssh
COPY etc/known_hosts.github /root/.ssh/known_hosts

# At runtime the entrypoint runs as www-data (PCD186) and writes id_rsa to
# $HOME/.ssh; mirror known_hosts there so private-plugin clones still validate
# the github.com host key.
RUN mkdir -p /var/www/.ssh
COPY etc/known_hosts.github /var/www/.ssh/known_hosts
RUN chown -R www-data:www-data /var/www/.ssh && chmod 700 /var/www/.ssh && chmod 644 /var/www/.ssh/known_hosts

# setup cgroupv2
RUN mkdir -p /etc/sysctl.d/
COPY etc/99-cgroup.conf /etc/sysctl.d/99-cgroup.conf
RUN cat /etc/sysctl.d/99-cgroup.conf

# install the PHP extensions we need
RUN apt-get update \
    && apt-get -y upgrade \
    && apt-get install -y --no-install-recommends vim libpng-dev libjpeg-dev mariadb-client unzip openssh-client git libcurl4-openssl-dev \
    && rm -rf /var/lib/apt/lists/* \
    && docker-php-ext-configure gd --with-jpeg \
    && docker-php-ext-install gd exif mysqli opcache bcmath \
    && a2enmod rewrite expires headers

# install phpredis extension from its pinned, checksummed GitHub release rather
# than pecl.php.net, whose outages failed both master builds during
# pc-dev-issues#418 (#2986). Upgrading phpredis = change both ARGs.
ARG PHPREDIS_VERSION=6.3.0
ARG PHPREDIS_SHA256=cb8f81df1a275599e4f8ddcfec7e1f65ed1953e6f5673649149fd680ebff4cad
RUN curl -fsSL -o /tmp/phpredis.tar.gz \
        "https://github.com/phpredis/phpredis/archive/refs/tags/${PHPREDIS_VERSION}.tar.gz" \
    && echo "${PHPREDIS_SHA256}  /tmp/phpredis.tar.gz" | sha256sum -c - \
    && docker-php-source extract \
    && mkdir -p /usr/src/php/ext/redis \
    && tar -xzf /tmp/phpredis.tar.gz --strip-components=1 -C /usr/src/php/ext/redis \
    && docker-php-ext-install redis \
    && docker-php-source delete \
    && rm -f /tmp/phpredis.tar.gz

# set recommended PHP.ini settings
# see https://secure.php.net/manual/en/opcache.installation.php
RUN { \
    echo 'opcache.memory_consumption=128'; \
    echo 'opcache.interned_strings_buffer=8'; \
    echo 'opcache.max_accelerated_files=4000'; \
    echo 'opcache.revalidate_freq=60'; \
    echo 'opcache.fast_shutdown=1'; \
    echo 'opcache.enable_cli=1'; \
    } > /usr/local/etc/php/conf.d/opcache-recommended.ini

COPY etc/apache-vhost.conf /etc/apache2/sites-enabled/000-default.conf
COPY etc/php.ini /usr/local/etc/php/php.ini

# Apache must listen on an unprivileged port so the container can run as non-root (PCD186).
RUN sed -i 's/^Listen 80$/Listen 8080/' /etc/apache2/ports.conf

# Fallback for APACHE_MAX_REQUEST_WORKERS (etc/apache-vhost.conf, wp-proudcity#2980).
# `apache2-foreground` and `apache2ctl` both source envvars; `:=` only sets the
# var if it's unset, so it never overrides the value bin/entrypoint.sh already
# exported. This just keeps `apache2ctl -t`/`-V` from a bare `kubectl exec`
# shell (which doesn't inherit the entrypoint's environment) from seeing an
# undefined variable.
RUN { \
    echo ': ${APACHE_MAX_REQUEST_WORKERS:=14}'; \
    echo 'export APACHE_MAX_REQUEST_WORKERS'; \
    } >> /etc/apache2/envvars

# For PCI scans this disables all our Apache information no matter how the scanner tries
# to scan stuff, and trust me they do weird stuff I had to dig for to make it work.
# See this for more information: https://github.com/proudcity/pc-dev-issues/issues/125
RUN echo "ServerTokens Prod\nServerSignature Off" > /etc/apache2/conf-available/harden.conf && \
    a2enconf harden && \
    a2disconf security


RUN mkdir -p /app
COPY composer.json /app/
WORKDIR /app

# Install composer.json file
RUN curl -k -o /tmp/composer.phar https://getcomposer.org/download/2.8.3/composer.phar \
    && mv /tmp/composer.phar /usr/local/bin/composer && chmod a+x /usr/local/bin/composer
# Composer installs our plugins and themes from git source, so each one lands
# with its .git directory: full history, private repo source and paid plugin
# source, sitting in the web root (pc-dev-issues#542). Nothing at runtime needs
# them. Strip them in this same RUN so they never reach an image layer; a
# delete in a later RUN would still ship them in this layer.
RUN --mount=type=ssh php -dmemory_limit=128M /usr/local/bin/composer install \
    && find /app/wordpress/wp-content/plugins /app/wordpress/wp-content/themes -name .git -prune -exec rm -rf {} +

# Explode out the gravityforms plugins in modules/*
#RUN   cp -r /app/wordpress/wp-content/plugins/gravityforms/modules/* /app/wordpress/wp-content/plugins && rm -r /app/wordpress/wp-content/plugins/gravityforms/modules

#RUN curl -o /tmp/markdown.zip https://littoral.michelf.ca/code/php-markdown/php-markdown-extra-1.2.8.zip \
#  	&& unzip /tmp/ markdown.zip -d  /app/wordpress/wp-content/plugins \
#  	&& mv  /app/wordpress/wp-content/plugins/PHP\ Markdown\ Extra\ 1.2.8/markdown.php  /app/wordpress/wp-content/plugins/ \
#  	&& rm -rf  /app/wordpress/wp-content/plugins/PHP\ Markdown\ Extra\ 1.2.8/ \
# && rm -rf /tmp/markdown.zip

RUN curl -o /tmp/wp-cli.phar https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/wp-cli.phar
RUN cd /tmp && chmod +x wp-cli.phar \
    && mv wp-cli.phar /usr/local/bin/wp

# COPY etc/.htaccess_extra .htaccess_extra
# RUN cat .htaccess_extra >> .htaccess && rm .htaccess_extra && cat .htaccess
# RUN cat /entrypoint.sh

WORKDIR /app/wordpress

#### --- Configure entrypoint ---
COPY bin/entrypoint.sh /entrypoint.sh
COPY bin /app/bin/
COPY updates /app/updates/
COPY www/ /app/wordpress

RUN mkdir -p .well-known
COPY /etc/security.txt /app/wordpress/.well-known/security.txt

RUN chmod -R +x /app/bin
RUN chmod 755 /app/wordpress/wp-content

RUN mkdir /app/wordpress/wp-content/uploads
# RUN mkdir /app/wordpress/wp-content/cache

RUN chmod 777 /app/wordpress/wp-content/uploads
RUN chmod 777 /app/wordpress/wp-content/cache

RUN chmod -R a+rX /app/wordpress
RUN chown -R www-data:www-data /app/wordpress
RUN chown -R www-data:www-data /var/www

# VOLUME /app/wordpress/wp-content/cache
EXPOSE 8080

ENV HOME=/var/www

USER www-data

# grr, ENTRYPOINT resets CMD now
ENTRYPOINT ["/entrypoint.sh"]
CMD ["apache2-foreground"]
#CMD apache2 -D FOREGROUND
