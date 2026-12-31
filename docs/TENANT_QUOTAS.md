# Tenant resource quotas

## API

Only a platform super administrator can read or change resource limits:

- \`GET /api/admin/tenants/{tenantId}/quotas\`
- \`PUT /api/admin/tenants/{tenantId}/quotas\`

The PUT body requires all four quota keys and a reason of 10–1000 characters:

\`\`\`json
{
  "max_bots": 3,
  "max_groups": 10,
  "max_admins": 5,
  "max_auto_schedules": 20,
  "reason": "Set limits for the tenant's current subscription tier"
}
\`\`\`

Each limit accepts a positive integer up to 1,000,000 or \`null\`. Null means unlimited. New tenants are initialized with null limits; the platform operator must assign subscription-tier limits explicitly. Every quota change is written to the admin audit hash chain as \`tenant.quotas_updated\`, including before/after values and the reason.

## Enforcement

| Resource | What counts | Enforcement point |
|---|---|---|
| Bots | All Bot records for the tenant, including disabled Bots | Bot provisioning transaction |
| Groups | Active bound groups | Telegram \`/bind\` command |
| Administrators | All non-super-admin tenant admin accounts, including disabled accounts | Admin creation transaction |
| Automatic schedules | Active and paused schedules | Schedule creation transaction |

Quota checks serialize on the tenant row before counting and creating the resource. Group binding and automatic schedule creation use equivalent row-locking checks in the PDO domain service. This prevents concurrent workers from exceeding a configured limit by racing separate requests.

Lowering a quota below current usage does not delete, disable or cancel existing resources. It blocks new resource creation until usage falls below the new limit. Existing packets, claims, refunds and scheduled packet settlement are not retroactively modified by a quota change.

## Current scope

Quotas are optional and default to unlimited until explicitly configured. They currently cover Bot count, active group count, tenant admin count and active/paused automatic schedule count. Group member counts, Telegram update volume, API request volume and storage quotas are not yet enforced. Those require separate metering and operational policies.
