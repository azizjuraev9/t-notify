FROM php:8.3-cli

# Установка зависимостей
RUN apt-get update && apt-get install -y \
    git \
    unzip \
    libzip-dev \
    && docker-php-ext-install zip \
    && rm -rf /var/lib/apt/lists/*

# Установка Composer
#COPY --from=composer:latest /usr/bin/composer /usr/bin/composer

# Рабочая директория
WORKDIR /var/www

## Копируем файлы
#COPY . /app

# Установка зависимостей
#RUN composer install --no-dev --optimize-autoloader

# Запуск бота
CMD ["php", "index.php"]