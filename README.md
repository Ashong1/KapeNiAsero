# Kape Ni Asero

A point-of-sale and inventory system for a café, built with Laravel 12, Bootstrap and Vite.

## What it does

- **Till:** product menu, sugar and ice options, discounts (senior, PWD, employee, promo), held orders, PDF receipts
- **Payments:** cash, or GCash, card and Maya through [PayMongo](https://www.paymongo.com)
- **Inventory:** recipes per product; each sale takes its ingredients from stock, with restocking, history and low-stock warnings
- **Shifts:** cashiers open the register with starting cash and count it when they close
- **Admin:** dashboard, sales reports (CSV and PDF), users, suppliers, void approvals, activity log, store settings

There are two roles. An **employee** sells, holds orders and requests voids, and must open a shift first. An **admin** can do everything and needs no shift.

## Set up

You need PHP 8.2 or later, Composer and Node.js.

```bash
composer install
cp .env.example .env
touch database/database.sqlite
php artisan key:generate
php artisan migrate --seed
php artisan storage:link
npm install
npm run build
php artisan serve
```

Open http://localhost:8000. The seeder creates a sample menu and two accounts, both with the password `password`, which must be changed at first login:

| Role | Email |
|---|---|
| Admin | `admin@gmail.com` |
| Employee | `staff@gmail.com` |

Change both before putting the system online. Do not run the seeder again on a live database: it resets ingredient stock to the sample amounts.

## Online payments

Set `PAYMONGO_SECRET_KEY` in `.env`. An online order works like this:

1. The order is saved as **Awaiting Payment**, its ingredients are taken from stock, and the customer goes to PayMongo's payment page.
2. When the customer returns, the system asks PayMongo whether the payment went through. Only then is the order completed.
3. If the customer cancels, the payment page is closed, the order is cancelled and the ingredients go back to stock.

If the customer pays or gives up without returning to the site, the order stays at Awaiting Payment. Use **Check Payment** or **Cancel Order** in Order History.

## Tests

```bash
php artisan test
```

The tests use an in-memory database and never contact PayMongo.

## Deploying to Vercel

`vercel.json` runs the app on Vercel. Set `APP_KEY`, the database, mail and PayMongo values as environment variables in the Vercel project, and run `php artisan migrate --force` against the live database after each update that adds migrations. Keep `APP_DEBUG` set to `false`: debug pages show internal details to visitors.
