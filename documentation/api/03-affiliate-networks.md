# Categories API

Manage campaign categories (the API's `aff-networks`).

Every path below is also served at `/categories` (from 1.9.81), and a request
may send `category_id` for `aff_network_id` and `category_name` for
`aff_network_name`. Answers keep the `aff_` names. Sending both names of one
field with different values is refused with 422.

## Endpoints

| Method | Path | Description |
| ------ | ---- | ----------- |
| `GET` | `/aff-networks` | List categories (paginated) |
| `GET` | `/aff-networks/{id}` | Get a single category |
| `POST` | `/aff-networks` | Create a category |
| `PUT` | `/aff-networks/{id}` | Update a category |
| `DELETE` | `/aff-networks/{id}` | Delete a category |
| `POST` | `/aff-networks/bulk-upsert` | Bulk create/update |

## Fields

| Field | Type | Required | Description |
| ----- | ---- | -------- | ----------- |
| `aff_network_name` | string | Yes | Category name (max 50) |
| `dni_network_id` | integer | No | Direct Network Integration ID |

Auto-generated on create: `aff_network_time` (unix timestamp).

## Example: Create Category

```bash
curl -X POST https://your-domain.com/api/v3/categories \
  -H "Authorization: Bearer YOUR_API_KEY" \
  -H "Content-Type: application/json" \
  -d '{ "category_name": "Partner A" }'
```
