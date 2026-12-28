FROM node:22-alpine AS frontend
WORKDIR /app
COPY package*.json ./
RUN npm ci --no-audit --no-fund
COPY index.html tsconfig.json vite.config.ts ./
COPY frontend ./frontend
COPY public ./public
COPY deploy/public ./deploy/public
ARG APP_BASE_PATH=/
ARG APP_TRANSPORT=websocket
RUN APP_BASE_PATH="$APP_BASE_PATH" APP_TRANSPORT="$APP_TRANSPORT" npm run build && \
    sed -i 's@api/index.php@index.php@' dist/.htaccess

FROM composer:2 AS dependencies
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --no-progress --no-scripts --no-autoloader

FROM php:8.3-apache
ENV APP_BASE_PATH=/
RUN docker-php-ext-install pdo_mysql pcntl && a2enmod rewrite headers
WORKDIR /app
COPY --from=dependencies /app/vendor ./vendor
COPY composer.json composer.lock ./
COPY backend ./backend
COPY --from=frontend /app/dist ./backend/public
COPY docker/apache.conf /etc/apache2/sites-available/000-default.conf
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
RUN composer dump-autoload --no-dev --optimize --no-interaction && \
    mkdir -p /app/var && chown -R www-data:www-data /app/var
EXPOSE 80 8081
