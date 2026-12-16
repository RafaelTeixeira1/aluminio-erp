#!/bin/sh
# Inicializacao do container no Render: prepara o banco e sobe o Apache.
set -e

cd /var/www/html

echo "[start] Aplicando migrations..."
php artisan migrate --force

echo "[start] Verificando dados iniciais..."
php artisan db:seed-if-empty

echo "[start] Publicando pasta de imagens..."
php artisan storage:link --force

echo "[start] Atualizando orcamentos vencidos..."
php artisan quotes:expire

# Feito aqui, e nao no build, porque as variaveis de ambiente so existem em execucao.
echo "[start] Gerando caches de configuracao, rotas e telas..."
php artisan optimize

# O agendador roda junto com o site, sem precisar de um servico extra.
php artisan schedule:work &

# Comandos acima rodam como root; o Apache precisa escrever nestas pastas.
chown -R www-data:www-data storage bootstrap/cache

exec apache2-foreground
