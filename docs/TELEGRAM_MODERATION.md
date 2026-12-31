# Telegram group moderation

## Operations

Tenant administrators/operators with the \`groups.manage\` permission can manage verified members from the group member directory:

- Ban a member permanently.
- Unban a previously banned member.
- Restrict member permissions.
- Promote a member and grant selected administrator rights.
- Demote an administrator.
- Synchronize the Telegram-visible administrator roster using \`getChatAdministrators\`.

API endpoints:

- \`POST /api/admin/groups/{groupId}/moderation\`
- \`POST /api/admin/groups/{groupId}/sync-administrators\`

Every moderation request requires a Telegram user ID and a reason of at least 10 characters. Restrict/promote requests include explicit permission booleans. The Bot must be active, the tenant must be active, and Telegram must confirm the API call before the local member directory is updated.

## Unknown delivery outcome

A timeout or broken connection to Telegram is treated as an unknown result, not a failure that can be blindly retried. The API returns HTTP 502 with \`outcome=unknown\`, records an audit event and instructs the operator to inspect the group before repeating the action. Telegram API rejections are returned as 422 and audited as failed actions. Successful actions are recorded in the administrator audit hash chain.

The Bot must have the corresponding Telegram administrator rights. Promotion, demotion, restriction and banning may fail if those rights are missing or the target user cannot be managed by the Bot.

## Member roster limitation

The official Telegram Bot API does not provide a method to enumerate every member of a group. The product therefore cannot perform a complete historical member roster backfill using a Bot token. It can:
- observe users who interact with the Bot;
- track join/leave and role updates delivered through \`chat_member\` updates when the Bot has the required administrator status and webhook subscription;
- backfill the administrator list returned by \`getChatAdministrators\`.

The UI labels unverified observations separately from Telegram-verified membership. A successful administrator sync is not represented as a complete member list.
