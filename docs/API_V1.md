# Hardware Store POS — REST API v1 Documentation

Version: `1.0`  
Base Endpoint: `<APP_URL>/api/v1/index.php`

---

## 1. Authentication

Every request must include a Bearer token issued from **Users & Access → API Tokens** (`modules/admin/api_tokens.php`):

```http
Authorization: Bearer hpos_<48-hex-characters>
```

- Tokens are stored only as SHA-256 hashes (`api_tokens.token_hash`). Plaintext tokens are shown **once** on creation.
- Every token is strictly bound to its issuing `tenant_id` — cross-tenant reads are impossible.
- Revoked tokens immediately return `403 Forbidden`.

---

## 2. Rate Limiting

- Default limit: **60 requests per UTC minute** per token (tracked in `api_rate_limits`).
- Response headers:
  - `X-API-Version: 1.0`
  - `X-RateLimit-Limit: 60`
  - `X-RateLimit-Remaining: <remaining>`
- Exceeding the quota returns `429 Too Many Requests`.

---

## 3. Endpoints (`GET`)

Pass the resource either via `?resource=<name>` or path info (`/api/v1/index.php/<name>`).

| Resource | Required Scope | Optional Query Params | Sensitive Fields Stripped |
| :--- | :--- | :--- | :--- |
| `products` | `products:read` | `id`, `limit` (1–100), `offset` | `cost_price` omitted |
| `inventory` | `inventory:read` | `id` (product_id), `warehouse_id`, `limit`, `offset` | — |
| `customers` | `customers:read` | `id`, `limit`, `offset` | — |
| `sales` | `sales:read` | `id`, `limit`, `offset` | — |
| `quotations` | `quotations:read` | `id`, `limit`, `offset` | — |
| `deliveries` | `deliveries:read` | `id`, `limit`, `offset` | — |
| `purchases` | `purchases:read` | `id`, `limit`, `offset` | — |

### Example Request

```bash
curl -H "Authorization: Bearer hpos_your_token_here" \
     "http://localhost/hardware-store-pos/api/v1/index.php?resource=products&limit=20&offset=0"
```

### Example Response (`200 OK`)

```json
{
  "resource": "products",
  "count": 1,
  "data": [
    {
      "id": 12,
      "name": "Portland Cement 50kg",
      "sku": "CEM-50KG",
      "barcode": "4791234567890",
      "selling_price": "2450.00",
      "wholesale_price": "2300.00",
      "contractor_price": "2350.00",
      "stock_qty": "140.0000",
      "reorder_level": 20,
      "category_name": "Cement & Masonry",
      "brand_name": "Tokyo Super",
      "unit_short": "bag"
    }
  ]
}
```

---

## 4. Error Responses

| HTTP Status | Meaning |
| :--- | :--- |
| `401 Unauthorized` | Missing or malformed `Authorization: Bearer` header |
| `403 Forbidden` | Invalid/revoked token or missing required resource scope |
| `404 Not Found` | Unknown resource name |
| `405 Method Not Allowed` | Non-GET HTTP method |
| `429 Too Many Requests` | Token exceeded 60 requests/minute |
| `500 Internal Server Error` | Unexpected server error (details logged internally, never leaked) |
