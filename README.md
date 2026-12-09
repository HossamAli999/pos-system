# Masar ERP

Masar ERP is a multi-tenant point of sale, inventory, accounting and HR system,
owned by Hossamali. One installation serves many independent businesses, each
with its own locations, users, products and transactions. The interface is in
Arabic and English.

## Setup

```bash
composer install
php artisan pos:setup --db-user=root --db-pass=secret --demo --test-db
php artisan serve --port=8765
```

`--demo` seeds demo businesses (login `admin` / `123456`). `--test-db` builds
the `pos_testing` database that the test suite runs against.

## Tests

```bash
vendor/bin/phpunit
```

Developer notes are in `CLAUDE.md`; backup and restore steps are in
`docs/BACKUP_RESTORE.md`.
