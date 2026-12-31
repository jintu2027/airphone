# Administrator activity history

## Console and API

The platform super-administrator console includes **管理员操作审计** at \`/operations/audit\`.

- \`GET /api/admin/operations/audit-events\` — paginated history, 50 events per page.
- Optional filters: \`tenant_id\`, \`actor_admin_id\`, \`action\`, \`from_date\`, \`to_date\`.
- \`GET /api/admin/operations/audit-chain/verify\` — recompute and verify the event hash chain.

Only platform super administrators can access these endpoints. Event details are structured JSON and the console displays the actor, tenant, action, subject and hash fields.

## Recorded high-risk actions

The current instrumentation records successful administrator login/logout and MFA lifecycle events; tenant creation, suspension/restoration and quota changes; tenant administrator creation/disable/role changes; custom role create/update/delete; Bot provisioning, activation, webhook resync and disable; group activation/disable; service plan, rate and subscription changes; SaaS top-up order creation and successful usage retry; and dual-control ledger adjustment requests, approvals and rejections.

Read-only page views and every background/Telegram delivery event are not recorded as administrator actions. Extend the instrumentation when adding new privileged mutation endpoints.

## Integrity and limitations

Each event includes the previous event hash and its own event hash. Appends serialize on the singleton chain-head row and are transactional with the corresponding state mutation where the controller owns that transaction. The verification endpoint detects event modification, deletion, reordering and an inconsistent chain head.

This is tamper-evident, not immutable against a privileged database administrator who can rewrite both events and the chain head. Production still requires restricted database roles, offsite/WORM checkpoints, retention/archival policy and alerting when verification fails. The current CI tamper test proves detection of a changed event; it does not prove DBA-proof immutability.
