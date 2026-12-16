# Pet Shop Web Application (PHP + Cloudflare D1 + Render)

An e-commerce web application for pet food and accessories with a customer storefront (catalog, search, cart, checkout, order tracking) and an AdminLTE-powered admin dashboard (products, inventory, orders, categories, sub-categories, settings).

## Technology Stack

- **Backend:** PHP 8.2 (Apache)
- **Database:** Cloudflare D1 (SQLite-compatible serverless database) via `D1Client` adapter (`pet_shop/classes/D1Client.php`)
- **Frontend:** HTML5, CSS3, Bootstrap 4, AdminLTE 3, jQuery, DataTables, Summernote, SweetAlert2
- **Container / Hosting:** Docker (`php:8.2-apache`) configured for Render (`render.yaml`, `Dockerfile`)
- **Optional Worker Layer:** Cloudflare Worker D1 API proxy (`cloudflare-worker/`)

## Project Structure

- `pet_shop/` — PHP web root (storefront, `admin/`, `classes/`, `inc/`, `uploads/`, `database/`)
- `pet_shop/classes/D1Client.php` — Cloudflare D1 REST/Worker client, `mysqli`-compatible result adapter, MySQL-to-SQLite query translator, and idempotent schema initializer
- `pet_shop/database/pet_shop_d1.sql` — SQLite/D1 schema, indexes, update triggers, and idempotent seed data
- `pet_shop/health.php` — Runtime & Cloudflare D1 health check endpoint
- `pet_shop/init_db.php` — Idempotent CLI / secret-protected HTTP database initializer
- `cloudflare-worker/` — Optional Cloudflare Worker proxy exposing `/query` and `/health` over a D1 binding
- `Dockerfile` & `docker-entrypoint.sh` — Production PHP + Apache container setup for Render
- `render.yaml` — Render Blueprint configuration

## Required Environment Variables

Configure these in your local `.env` (never commit `.env`) and in Render **Environment Variables**:

| Variable | Description |
| --- | --- |
| `CLOUDFLARE_ACCOUNT_ID` | Cloudflare Account ID |
| `CLOUDFLARE_API_TOKEN` | Cloudflare API Token with **Account -> D1 -> Edit** permission |
| `D1_DATABASE_ID` | Cloudflare D1 Database UUID |
| `D1_API_URL` | *(Optional)* Deployed Cloudflare Worker URL if using Worker proxy mode |
| `D1_API_SECRET` | *(Optional)* Shared bearer secret for Worker proxy and HTTP `/init_db.php` |
| `BASE_URL` | *(Optional)* Public base URL with trailing slash (e.g. `https://pet-shop.onrender.com/`). Auto-detected if omitted. |
| `APP_DEBUG` | `0` in production (`1` for local error display) |

## Cloudflare D1 Setup

1. Create a D1 database in Cloudflare Dashboard (or `npx wrangler d1 create pet_shop_db`) and note the **Database ID** and **Account ID**.
2. Create an API Token in Cloudflare with **Account -> D1 -> Edit** permission scoped to your account.
3. Initialize the schema and seed data using any of these methods:
   - **Automatic on first boot:** The app automatically executes `pet_shop/database/pet_shop_d1.sql` on startup if `system_info` does not exist yet.
   - **Via Wrangler CLI:**
     ```bash
     npx wrangler d1 execute pet_shop_db --remote --file=pet_shop/database/pet_shop_d1.sql
     ```
   - **Via PHP CLI:**
     ```bash
     php pet_shop/init_db.php
     ```
   - **Via HTTP (when `D1_API_SECRET` is set):**
     ```bash
     curl -H "Authorization: Bearer <D1_API_SECRET>" https://your-app.onrender.com/init_db.php
     ```

### Optional Cloudflare Worker Mode

1. Update `database_id` in `cloudflare-worker/wrangler.toml`.
2. Deploy from `cloudflare-worker/`:
   ```bash
   npm install
   npx wrangler secret put D1_API_SECRET
   npm run deploy
   ```
3. Set `D1_API_URL` (your Worker URL) and `D1_API_SECRET` in Render environment variables.

## Local Development

1. Copy `.env.example` to `.env` and fill in your Cloudflare D1 credentials:
   ```bash
   cp .env.example .env
   ```
2. Run with Docker:
   ```bash
   docker build -t pet-shop .
   docker run -p 8080:80 --env-file .env pet-shop
   ```
   Or with PHP 8.2 built-in server / Apache pointing DocumentRoot to `pet_shop/`.
3. Verify health at `http://localhost:8080/health.php`.

## Render Deployment Instructions

1. Push this repository to GitHub (ensure `.env` is ignored and no secrets are committed).
2. In Render Dashboard, click **New + -> Web Service** (or **Blueprint** using `render.yaml`) and connect your GitHub repository.
3. Select **Docker** as the runtime (`Dockerfile` at repo root).
4. Add the environment variables (`CLOUDFLARE_ACCOUNT_ID`, `CLOUDFLARE_API_TOKEN`, `D1_DATABASE_ID`, `BASE_URL`, and optionally `D1_API_URL`, `D1_API_SECRET`).
5. Set Health Check Path to `/health.php` and deploy.
6. After deployment, verify `/health.php` returns `{"status":"ok","database":"connected",...}` and open the storefront `/` and admin panel `/admin/`.

## Default Seed Credentials (Demo Data)

- **Admin Panel (`/admin/`):** `admin` / `admin123` (change immediately in production)
- **Sample Customer (`/`)**: `jsmith@sample.com` / `jsmith123`
