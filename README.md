# Alumínio ERP

Sistema ERP comercial e operacional para distribuidora de alumínio/vidros, com foco em vendas, estoque, financeiro, segurança e operação.

## Visão geral

Este projeto foi desenvolvido com Laravel para atender um fluxo de ponta a ponta:

- Gestão de clientes e fornecedores
- Catálogo de produtos com dados técnicos
- Orçamentos com itens e desenho técnico
- Conversão de orçamento em venda
- Movimentação e controle de estoque
- Contas a pagar, contas a receber e fluxo de caixa
- Relatórios gerenciais (incluindo DRE)
- API com controle de acesso por perfil
- Observabilidade, auditoria e rotinas operacionais

## Stack

- PHP 8 + Laravel
- Blade + Vite
- SQLite/MySQL
- Docker + Docker Compose
- PHPUnit (testes de unidade e integração/feature)

## Destaques técnicos

- Segurança por perfis (`admin`, `vendedor`, `estoquista`, `operador`)
- Rate limiting para autenticação e APIs protegidas
- Trilha de auditoria para ações críticas
- Endpoints operacionais:
  - health
  - readiness
  - preflight
  - metrics
  - backup/list/verify
- Backup/restore com validação de integridade (checksum SHA-256)

## Arquitetura resumida

- `src/app/Http/Controllers/Web`: fluxos web
- `src/app/Http/Controllers/Api`: endpoints da API
- `src/app/Services`: regras e orquestração de domínio
- `src/database/migrations`: evolução de banco
- `src/tests/Feature`: cenários de negócio, segurança e operações
- `docker-compose.yml` + `scripts/dapp`: execução padronizada em container

## Como rodar localmente (Docker)

```bash
docker compose up -d --build
./scripts/dapp php artisan key:generate
./scripts/dapp php artisan migrate --force
./scripts/dapp php artisan db:seed --force
```

Aplicação web:

- `http://localhost:8080`

## Como rodar sem Docker

```bash
cd src
composer install
npm install
cp .env.example .env
php artisan key:generate
php artisan migrate
php artisan db:seed
npm run build
php artisan serve
```

## Testes

```bash
./scripts/dapp php artisan test
```

Pipeline de CI:

- GitHub Actions em `.github/workflows/ci.yml`
- Executa validacao de contrato OpenAPI e suite completa em push/PR para `main`


O CI roda a suíte em SQLite e em MariaDB, porque a produção usa MySQL.

## Usuários iniciais

Em ambiente local, `php artisan db:seed` cria dados de exemplo e três usuários com a senha `12345678`: `admin@example.com`, `vendedor@example.com` e `estoque@example.com`. Esse seeder se recusa a rodar em produção.

Em produção, o primeiro administrador é criado na inicialização, com `ADMIN_EMAIL` e `ADMIN_PASSWORD` (mínimo 12 caracteres), somente se o banco ainda não tiver usuários.

## Regras de negócio

- Orçamento `aberto` ou `aprovado` mantém os preços combinados; para usar o catálogo atual, marque a opção na edição.
- Só orçamento `aberto` ou `aprovado`, dentro da validade, vira venda. Depois de convertido, fica travado.
- Orçamento expirado ou cancelado é final. Para retomar a negociação, duplique: a cópia nasce com nova validade e preços atuais.
- Ao confirmar a venda, escolhe-se a forma de pagamento. Dinheiro, Pix e débito recebidos no ato entram direto no caixa; crédito, boleto e a prazo viram contas a receber.
- Só o admin cancela vendas. O cancelamento devolve estoque, cancela títulos e lança a devolução no caixa.
- Vidro é cobrado por m², perfil por barra de 6 m. Os padrões de projeto usados estão em `src/docs/padroes-de-projeto.md`.
- Faturamento conta apenas vendas confirmadas. O custo do DRE é a média das compras recebidas.

## API e perfis de acesso

As rotas de API usam autenticação por token e autorização por perfil.

- `admin`: acesso completo (inclusive financeiro)
- `vendedor`: operação comercial com restrição de campos financeiros
- `estoquista`: operação de estoque, sem valores de vendas e orçamentos
- `operador`: acesso operacional restrito

## Screenshots

Logo do projeto:

![Logo do projeto](src/public/images/company-logo.png)

Sugestão para portfólio: incluir imagens reais das telas em `docs/screenshots/` (dashboard, orçamento, vendas, estoque, financeiro e métricas operacionais).

## Release

- Tag publicada: `v1.0.0`
- Notas prontas: `RELEASE_NOTES_v1.0.0.md`

## Hardening e operacao

- Exemplo de variaveis para producao: `src/.env.production.example`
- Checklist de deploy/hardening: `src/docs/deploy/production-checklist.md`
- Contrato OpenAPI: `src/docs/openapi/openapi.json`

## Estrutura do repositório

```text
.
├── docker/
├── scripts/
├── src/
│   ├── app/
│   ├── database/
│   ├── resources/
│   ├── routes/
│   └── tests/
└── docker-compose.yml
```

## Autor

Rafael Teixeira
