# Reseller Hub (PHP 7.4+ / MySQL)

## Install
1. Create a MySQL database, import `sql/schema.sql`.
2. Edit `config.php` (DB + admin password hash: `php -r "echo password_hash('pass', PASSWORD_DEFAULT);"`).
3. Upload to hosting (Apache, mod_rewrite). Panel: `/admin/`  API: `/api/v1/...`
4. Admin -> Suppliers -> add your 3 supplier APIs (use YOUR tokens) -> Sync.
   TM Panel has no catalog endpoint: add its plans in Products (ext_id = plan_id).
5. Cron every 10 min: `php cron/sync.php`
6. Admin -> Resellers -> create reseller, top up balance, give them the API key.

## Reseller API (Authorization: Bearer rk_xxx)
GET  /api/v1/balance
GET  /api/v1/products
POST /api/v1/generate   {"product_id":5,"quantity":1,"client_ref":"optional-unique-id"}
GET  /api/v1/history?limit=20

Price shown to resellers = supplier cost + markup (default 10%, global or per supplier).
Supplier names/costs are never exposed. client_ref prevents double charging on retries.
Order status "review" = supplier response unclear: charge is kept; check in Admin -> Orders, then Complete or Refund.
