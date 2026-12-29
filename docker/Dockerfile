# Wersja przypięta: bin/deploy-prod.sh buduje obraz bez --pull, więc ruchomy tag 8.4-fpm mógłby zostać stary.
FROM php:8.4.29-fpm

RUN apt-get update && apt-get install -y \
    git \
    unzip \
    zip \
    libzip-dev \
    libicu-dev \
    libonig-dev \
    curl \
    && docker-php-ext-install intl mbstring zip \
    && apt-get clean \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer

WORKDIR /var/www