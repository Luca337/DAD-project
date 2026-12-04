# Usa a imagem oficial do PHP 8.4 com o servidor Apache
FROM php:8.4-apache

# Instala as ferramentas do sistema e dependências para o SQLite
RUN apt-get update && apt-get install -y \
    git \
    curl \
    zip \
    unzip \
    sqlite3 \
    libsqlite3-dev \
    && apt-get clean && rm -rf /var/lib/apt/lists/*

# Instala a extensão do PHP para o SQLite
RUN docker-php-ext-install pdo_sqlite

# Ativa o módulo de reescrita do Apache (obrigatório para as rotas do Laravel funcionarem)
RUN a2enmod rewrite

# Altera a pasta principal do Apache para a pasta "public" do Laravel
ENV APACHE_DOCUMENT_ROOT=/var/www/html/public
RUN sed -ri -e 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/sites-available/*.conf
RUN sed -ri -e 's!/var/www/!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/apache2.conf /etc/apache2/conf-available/*.conf

# Instala o Composer diretamente da imagem oficial
COPY --from=composer:latest /usr/bin/composer /usr/bin/composer

# Define a pasta de trabalho dentro do contentor
WORKDIR /var/www/html

# Copia todos os ficheiros do teu projeto para dentro do contentor
COPY . .

# Instala as dependências do Laravel
RUN composer install --optimize-autoloader

# Cria o ficheiro da base de dados SQLite (caso não exista) e garante as permissões
RUN touch database/database.sqlite
RUN chown -R www-data:www-data /var/www/html/storage /var/www/html/bootstrap/cache /var/www/html/database

# Cria o ficheiro da base de dados SQLite, gera a key, corre migrations/seeder e garante permissões
RUN cp -n .env.example .env \
    && touch database/database.sqlite \
    && php artisan key:generate --force \
    && php artisan migrate --force --seed \
    && chown -R www-data:www-data /var/www/html/storage /var/www/html/bootstrap/cache /var/www/html/database

EXPOSE 80
# Expõe o porto 80 (onde o Apache vai estar a ouvir)
EXPOSE 80