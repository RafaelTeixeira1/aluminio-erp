# Deploy na Render (Laravel + Docker)

Este guia foi feito para publicar o projeto na Render com:

- 1 Web Service (aplicacao, com o agendador rodando no mesmo container)

## 1) O que voce precisa

- Repositorio no GitHub (ja pronto)
- Conta na Render
- Banco MySQL externo (Render nao oferece MySQL gerenciado)

Sugestoes de MySQL gerenciado:

- PlanetScale
- Aiven MySQL
- Neon + compatibilidade MySQL nao se aplica, use apenas MySQL real

## 2) Arquivos ja preparados no projeto

- `docker/Dockerfile.render`
- `render.yaml`

## 3) Criar os servicos pela Blueprint

1. Na Render, clique em `New +`.
2. Escolha `Blueprint`.
3. Selecione este repositorio.
4. A Render vai ler `render.yaml` e criar:
   - `aluminio-erp-web`

O blueprint esta configurado para buscar segredos no Environment Group:

- `aluminio-erp-prod-secrets`

## 4) Criar Environment Group de segredos

No painel da Render:

1. Entre em `Environment Groups`.
2. Clique em `+ New Environment Group`.
3. Nome: `aluminio-erp-prod-secrets`.
4. Adicione as chaves abaixo.

## 5) Variaveis de ambiente (key/value)

Adicione estes segredos no grupo `aluminio-erp-prod-secrets`:

Obrigatorias:

- `APP_URL` = URL publica do web service (ex: `https://aluminio-erp-web.onrender.com`)
- `APP_KEY` = chave Laravel (formato `base64:...`)
- `DB_HOST` = host do MySQL
- `DB_DATABASE` = nome do banco
- `DB_USERNAME` = usuario do banco
- `DB_PASSWORD` = senha do banco
- `MAIL_HOST` = host SMTP
- `MAIL_USERNAME` = usuario SMTP
- `MAIL_PASSWORD` = senha SMTP
- `MAIL_FROM_ADDRESS` = email remetente
- `ADMIN_EMAIL` = email do primeiro administrador
- `ADMIN_PASSWORD` = senha do primeiro administrador (minimo 12 caracteres; usada so com o banco vazio)

Depois, linke esse grupo ao servico `aluminio-erp-web`.

Ja definidos no blueprint (nao sensiveis):

- `APP_ENV=production`
- `APP_DEBUG=false`
- `DB_CONNECTION=mysql`
- `DB_PORT=4000` (TiDB Cloud)
- `MYSQL_ATTR_SSL_CA=/etc/ssl/certs/ca-certificates.crt`
- `CACHE_STORE=database`
- `SESSION_DRIVER=database`
- `QUEUE_CONNECTION=database`

## 6) Como gerar APP_KEY

Opcao simples local:

1. No seu ambiente local, com o projeto rodando:

```bash
cd src
php artisan key:generate --show
```

2. Copie o valor (ex: `base64:...`) e cole em `APP_KEY` na Render.

## 7) Primeiro deploy

Ao iniciar, o container aplica as migracoes, cria o administrador (se o banco estiver vazio),
publica a pasta de imagens e liga o agendador. Nao e preciso rodar comandos no Shell.

Depois de entrar pela primeira vez, troque a senha em `/perfil` e remova `ADMIN_PASSWORD` da Render.

O disco do container e apagado a cada deploy. Baixe o backup em `Configuracoes Comerciais`
e, para manter as imagens enviadas, configure um disco persistente em `storage/app`.

## 8) Validacao rapida

No navegador:

- `https://SEU-WEB-SERVICE/login`

No shell da Render:

```bash
php artisan ops:preflight
php artisan ops:backup --label=render-primeiro-deploy
```

## 9) Dominio proprio (cliente)

1. No servico web, abra `Settings > Custom Domains`.
2. Adicione `app.seudominio.com.br`.
3. Configure o DNS conforme instrucoes da Render.
4. Aguarde SSL automatico.

## 10) Problemas comuns

- Erro 500 apos deploy: geralmente `APP_KEY` vazio ou credencial de DB incorreta.
- Login sem sessao: confirme `APP_URL` correto e HTTPS.
- Tarefas diarias nao rodam: o agendador para quando o servico hiberna. Os vencidos sao atualizados tambem a cada inicio, e a conversao sempre confere a validade.
