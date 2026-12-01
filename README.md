# Zanix ERP

Multi-tenant ERP for businesses in Iraq and Kurdistan. Product and engineering spec: [docs/ZANIX_ERP_SPEC.md](docs/ZANIX_ERP_SPEC.md). Joining the project? Read [docs/DEVELOPING.md](docs/DEVELOPING.md).

## Requirements
PHP 8.4 (pgsql, intl, bcmath, redis), Composer, PostgreSQL 16, Redis, Node 22.

## Setup (local)
```sh
composer install
cp .env.example .env && php artisan key:generate
createdb zanix_landlord && createdb zanix_testing
php artisan migrate
php artisan zanix:owner:create            # owner portal account
php artisan zanix:tenant:create acme      # tenant at acme.zanix.test
```
With Laravel Herd: `herd link zanix`. Then open http://zanix.test/owner and http://acme.zanix.test.

## Tests
```sh
php artisan test
vendor/bin/pint --test
```
