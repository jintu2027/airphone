# Tenant suspension and restoration

## Platform API

Only a platform super administrator can change tenant state:

- \`PATCH /api/admin/tenants/{tenantId}/status\` — suspend or restore a tenant.

Request body:

\`\`\`json
{
  "status": "suspended",
  "reason": "Pause tenant while reviewing a verified compliance issue"
}
\`\`\`

\`status\` must be \`active\` or \`suspended\`. A reason of 10–1000 characters is mandatory. A real state transition is recorded in the platform audit hash chain as \`tenant.suspended\` or \`tenant.restored\`. Repeating the current state is idempotent and does not add another event.

## Suspension behavior

Suspension is a controlled pause, not destructive deletion:

- Tenant-scoped administrator endpoints are denied by the tenant permission middleware.
- New Bot provisioning is rejected.
- Existing Bots remain authenticated so Telegram callback claims can still settle existing packets.
- New packet creation is blocked at the ledger service, not only in the command handler.
- Existing packets can still be claimed; owners can still cancel active packets and receive the unused frozen U back.
- Existing automatic schedules are not deleted or marked failed. The scheduler skips suspended tenants and resumes due schedules after the tenant is restored.
- New automatic-packet authorizations, schedules and manual schedule resumes are rejected while suspended.
- Telegram \`/start\`, \`/balance\`, \`/cancelpacket\` and \`/autostop\` remain available. Other slash commands receive a suspension notice and do not execute.

The suspension transition locks the tenant row. Packet creation and automatic dispatch also lock/check that row inside their transaction, giving the suspension and new financial actions a consistent database boundary. A packet already committed before suspension remains valid.

## Operational cautions

Suspension does not reverse prior ledger entries, delete Bots, remove groups, cancel existing packet claims, or erase automatic-packet authorization history. If a tenant should never resume, separately revoke authorizations and disable its Bots after handling outstanding packets and refunds.

Resource quotas are managed separately from the \`status\` field. Platform administrators can configure Bot, active-group, tenant-admin and active/paused schedule limits; see TENANT_QUOTAS.md. Suspension and quotas are independent controls.
