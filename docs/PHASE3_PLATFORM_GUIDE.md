# Hardware Store POS V2 — Phase 3 Platform, Mobile, Storefront & AI Guide

## 1. Multi-Branch Pricing & Isolation
- Configure branch-specific retail/wholesale selling prices and branch-level SKU availability under **Branches → Branch Pricing** (`modules/branches/pricing.php`).
- `PricingService::resolveLinePricing()` automatically applies `branch_product_prices` when a `branch_id` context is active (both in POS billing and online storefront ordering).
- Staff assigned to a branch (`users.assigned_branch_id`) remain pinned to their branch across POS, reports, and AI Assistant queries.

## 2. Mobile Inventory PWA (`modules/mobile/inventory.php`)
- Mobile-first interface using native browser `BarcodeDetector` camera scanning (with automatic keyboard-wedge / manual fallback).
- Displays real-time warehouse & bin (`aisle-rack-bin`) inventory breakdown.
- **Offline Cycle Counting:** Counts recorded while offline queue safely in `localStorage`. On reconnect, `ajax/mobile_inventory_ajax.php` compares the scanned `expected_system_qty` against live server stock and returns HTTP `409 Conflict` if stock changed while offline—preventing silent overwrites.

## 3. Public Online Catalogue, Customer Portal & POS Sync
- **Public Catalogue (`store/index.php`):** Unauthenticated browsing by category, brand, and preferred branch. Strictly strips `cost_price`, margins, and internal staff data. Supports Online Orders and Quotation/BOQ requests.
- **Customer Portal (`store/portal.php`):** Uses isolated session `CustomerPortalAuth` (`customer_accounts`). Every query filters strictly by `(customer_id, tenant_id)` and `assertOwnsRecord()` blocks cross-customer access.
- **Atomic POS Sync (`modules/online_orders/index.php`):** Online orders start as `pending_confirmation` without prematurely deducting stock. Clicking **Sync to POS Sale** runs `OnlineOrderService::syncOrderToPosSale()` inside a `FOR UPDATE` row lock with a `UNIQUE` `synced_sale_id` constraint—guaranteeing inventory is deducted **exactly once**.

## 4. AI Demand Forecasting & Business Analytics Assistant
- **Demand Forecasting (`app/Services/DemandForecastService.php`, `modules/ai/forecasting.php`):**
  - Extracts 90 days of cleaned daily non-voided sales (with mild 3σ Winsorization when ≥ 14 active days exist).
  - Performs out-of-sample walk-forward validation across 3 statistical models (`SMA-7`, `Holt-Linear-ES`, `Seasonal-DOW-ES`) and selects the lowest-MAE model per SKU.
  - Computes statistically justified 80% prediction intervals (`lower_bound` – `upper_bound`) and explicitly marks SKUs with sparse sales history as `LOW` confidence with a visible caveat.
  - Generates traceable purchase recommendations linking best historical/catalog supplier quotes and converts to `Purchase Requisitions` requiring human manager approval.
- **AI Business Assistant (`app/Services/AiAnalyticsAssistantService.php`, `modules/ai/assistant.php`):**
  - **Zero unrestricted SQL:** Routes questions exclusively to parameterized, whitelisted analytics handlers.
  - Enforces user permissions (`reports.view`, `customers.manage`, `inventory.manage`, `purchases.manage`) and `assigned_branch_id` isolation.
  - Tags every response as either **Verified Historical Data** or **AI Statistical Prediction** and logs every query in `audit_logs`.

## 5. Scheduled Background Worker & Cron Jobs
Configure cron on your Ubuntu VPS (`crontab -e`):

```cron
# Process queued notifications & operational alerts every 5 minutes
*/5 * * * * /usr/bin/php /var/www/hardware-store-pos/scripts/process_jobs.php >> /var/log/hwpos-jobs.log 2>&1

# Retrain & refresh 14-day demand forecasts nightly at 01:30
30 1 * * * /usr/bin/php /var/www/hardware-store-pos/scripts/process_jobs.php --forecasts >> /var/log/hwpos-forecasts.log 2>&1

# Encrypted AES-256-CBC database backup nightly at 02:00
0 2 * * * /usr/bin/php /var/www/hardware-store-pos/scripts/backup_cron.php >> /var/log/hwpos-backup.log 2>&1
```

External notification channels (`email`, `sms`, `webhook`) are disabled by default and configured per tenant at **Notifications → Channels & Templates** (`modules/notifications/channels.php`) without hardcoded credentials.
