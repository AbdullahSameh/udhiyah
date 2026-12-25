# Udhiyah

A private system for running a seasonal cow-udhiyah business: customers, reservations, farms, cow groups and payments, through an Arabic and English panel and a Telegram bot.

## Development

You need Docker and `make`. **All PHP runs inside Docker.** Don't run `php` or `composer` on the host: the app needs PHP 8.4.

First run:

```sh
make install
make up
make artisan ARGS="migrate"
```

Create a user (it asks for a password of at least 8 characters, so it needs a real terminal):

```sh
docker compose -f deploy/docker-compose.dev.yml exec app php artisan app:create-user you@example.com --name="Your name"
```

The panel is at http://127.0.0.1:8100/admin. To use another port, run `APP_PORT=8200 make up`.

| Command | What it does |
|---|---|
| `make install` | Create `backend/.env` with its key and install the PHP packages. |
| `make up` / `make down` | Start or stop the stack. The data stays in a Docker volume. |
| `make test` | Run all tests. `make test FILTER='Money'` runs a part of them. |
| `make pint` / `make pint-check` | Fix or only check the code style. |
| `make stan` | Static analysis. |
| `make check` | Everything above that must pass before a pull request: style, analysis and all tests. |
| `make artisan ARGS="..."` | Run an Artisan command. |
| `make composer ARGS="..."` | Run Composer. |
| `make sh` | Open a shell in the app container. |

Two Artisan commands about money:

| Command | What it does |
|---|---|
| `make artisan ARGS="app:check-finances"` | Check that all recorded money adds up. It changes nothing, and it also runs every night at 03:00 Cairo time. A problem ends with exit code 1 and a critical log entry. |
| `make artisan ARGS="app:demo-season"` | Fill a new season (2030, or `--year=2031`) with invented data to try the panel. Money records can't be deleted, so use it only on a database you can throw away. It refuses to run in production. |

Tests run only on the PostgreSQL database `udhiyah_test`. They refuse to start on any database whose name doesn't end in `_test`, and they can't reach the network.
