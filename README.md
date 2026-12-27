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
| `make bot` | Fetch messages for the test bot (needs `TELEGRAM_BOT_TOKEN` in `backend/.env`). Stop it with Ctrl+C. |
| `make restart-workers` | Restart the queue and scheduler, which keep old code and settings in memory. |
| `make sh` | Open a shell in the app container. |

### The Telegram bot

Development uses a **test** bot, never the live one.

1. Send `/newbot` to [@BotFather](https://t.me/BotFather) and copy the token it gives you.
2. Put both values in `backend/.env`. That file is ignored by Git; the token belongs nowhere else.

   ```sh
   TELEGRAM_BOT_TOKEN=...
   TELEGRAM_BOT_USERNAME=your_test_bot
   ```

3. Run `make restart-workers`, then `make bot` and leave it running. It fetches messages, so no public address is needed.
4. In the panel, open Users, then a user, then **Link Telegram**, and open the link on the phone. A code works once.

The bot answers linked, active users only, in a private chat and in the one linked team group. Nothing is saved before someone presses [Confirm]. Whatever wasn't confirmed waits under "Unfinished operations", in the bot and in the panel. `/health/core` says `telegram: stale` when messages or answers wait longer than 5 minutes.

### The team group

One private Telegram group in which everybody hears what was saved, and writes payments and reservations. Set it up once:

1. In @BotFather send `/setprivacy`, choose the bot, then **Disable**. Otherwise the bot can't read what people write in the group. If it is in the group already, remove it and add it again.
2. Create a private group with the users of the system only, and hide the chat history from new members.
3. In the panel, open **Team group**, press **Link a group** and open the link. Leave the bot an ordinary member, and write under your own name.
4. Pin the first message of the bot.

What was saved before the group was linked isn't posted. Ordinary talk and photos that belong to no operation aren't kept. When someone who isn't a user joins, nothing is posted or taken until they have left. The group is checked every 5 minutes, or at once with `make artisan ARGS="telegram:check-group"`. Don't run `app:demo-season` while a group is linked: everything it saves would be posted there.

The scheduler does all of this. After changing the code, run `make restart-workers`.

Two Artisan commands about money:

| Command | What it does |
|---|---|
| `make artisan ARGS="app:check-finances"` | Check that all recorded money adds up. It changes nothing, and it also runs every night at 03:00 Cairo time. A problem ends with exit code 1 and a critical log entry. |
| `make artisan ARGS="app:demo-season"` | Fill a new season (2030, or `--year=2031`) with invented data to try the panel. Money records can't be deleted, so use it only on a database you can throw away. It refuses to run in production. |

Tests run only on the PostgreSQL database `udhiyah_test`. They refuse to start on any database whose name doesn't end in `_test`, and they can't reach the network.
