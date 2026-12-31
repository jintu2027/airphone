<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { ElMessage } from 'element-plus'
import { api } from '../api/client'
import { useAuthStore } from '../stores/auth'

interface MemberRow {
  telegram_user_id: string
  username: string | null
  first_name: string | null
  last_name: string | null
  is_bot: boolean
  member_status: string
  is_member: boolean
  is_admin: boolean
  membership_verified: boolean
  joined_at: string | null
  left_at: string | null
  membership_updated_at: string | null
  first_seen_at: string
  last_seen_at: string
  last_update_id: number | null
  available: string | null
  frozen: string | null
}

const route = useRoute()
const router = useRouter()
const auth = useAuthStore()
const groupId = Number(route.params.groupId)
const group = ref<{ id: number; tenant_id: number; title: string; chat_id: string; status: string } | null>(null)
const rows = ref<MemberRow[]>([])
const loading = ref(false)
const page = ref(1)
const total = ref(0)
const search = ref('')
const note = ref('')
const moderationVisible = ref(false)
const moderationBusy = ref(false)
const selectedMember = ref<MemberRow | null>(null)
const moderationAction = ref<'ban' | 'unban' | 'restrict' | 'promote' | 'demote'>('ban')
const moderationReason = ref('')
const moderationPermissions = ref<string[]>([])
const canModerate = computed(() => Boolean(auth.user?.is_super_admin || auth.user?.permissions.includes('groups.manage')))
const permissionOptions = computed(() => moderationAction.value === 'restrict'
  ? [
      { key: 'can_send_messages', label: '发送消息' },
      { key: 'can_send_audios', label: '发送音频' },
      { key: 'can_send_documents', label: '发送文件' },
      { key: 'can_send_photos', label: '发送图片' },
      { key: 'can_send_videos', label: '发送视频' },
      { key: 'can_send_video_notes', label: '发送视频便笺' },
      { key: 'can_send_voice_notes', label: '发送语音' },
      { key: 'can_send_polls', label: '发送投票' },
      { key: 'can_send_other_messages', label: '发送其他消息' },
      { key: 'can_add_web_page_previews', label: '添加网页预览' },
    ]
  : [
      { key: 'can_manage_chat', label: '管理群组' },
      { key: 'can_delete_messages', label: '删除消息' },
      { key: 'can_manage_video_chats', label: '管理视频聊天' },
      { key: 'can_restrict_members', label: '限制成员' },
      { key: 'can_promote_members', label: '提升管理员' },
      { key: 'can_change_info', label: '修改群信息' },
      { key: 'can_invite_users', label: '邀请成员' },
      { key: 'can_post_stories', label: '发布动态' },
      { key: 'can_edit_stories', label: '编辑动态' },
      { key: 'can_delete_stories', label: '删除动态' },
      { key: 'can_pin_messages', label: '置顶消息' },
      { key: 'can_manage_topics', label: '管理话题' },
    ])

const title = computed(() => group.value?.title || group.value?.chat_id || `群组 #${groupId}`)

async function loadMembers(): Promise<void> {
  loading.value = true
  try {
    if (!auth.user && auth.isAuthenticated) await auth.loadUser()
    const params: Record<string, string | number> = { page: page.value }
    if (search.value.trim()) params.q = search.value.trim()
    const { data } = await api.get(`/admin/groups/${groupId}/members`, { params })
    group.value = data.group
    rows.value = data.data.data as MemberRow[]
    total.value = data.data.total as number
    note.value = data.directory_note as string
  } catch (error: unknown) {
    const response = error as { response?: { status?: number; data?: { message?: string } } }
    ElMessage.error(response.response?.data?.message || '成员目录加载失败')
    if (response.response?.status === 404) await router.replace('/groups')
  } finally {
    loading.value = false
  }
}

async function syncAdministrators(): Promise<void> {
  try {
    const { data } = await api.post(`/admin/groups/${groupId}/sync-administrators`)
    ElMessage.success(data.message || '群管理员同步完成')
    await loadMembers()
  } catch (error: unknown) {
    const message = (error as { response?: { data?: { message?: string } } }).response?.data?.message
    ElMessage.error(message || '同步群管理员失败')
  }
}

function openModeration(row: MemberRow): void {
  if (!row.membership_verified) {
    ElMessage.warning('该成员状态尚未由 Telegram 验证，暂不能执行群管理操作')
    return
  }
  selectedMember.value = row
  moderationAction.value = row.is_member ? 'ban' : 'unban'
  moderationReason.value = ''
  moderationPermissions.value = []
  moderationVisible.value = true
}

async function submitModeration(): Promise<void> {
  if (!selectedMember.value || moderationReason.value.trim().length < 10) {
    ElMessage.warning('请填写至少 10 个字符的操作原因')
    return
  }
  if (moderationAction.value === 'promote' && moderationPermissions.value.length === 0) {
    ElMessage.warning('请至少选择一项管理员权限')
    return
  }
  moderationBusy.value = true
  try {
    const payload: Record<string, unknown> = {
      action: moderationAction.value,
      telegram_user_id: selectedMember.value.telegram_user_id,
      reason: moderationReason.value.trim(),
    }
    if (moderationAction.value === 'restrict' || moderationAction.value === 'promote') {
      payload.permissions = Object.fromEntries(
        permissionOptions.value.map(option => [option.key, moderationPermissions.value.includes(option.key)]),
      )
    }
    const { data } = await api.post(`/admin/groups/${groupId}/moderation`, payload)
    ElMessage.success(data.message || '群管理操作已提交')
    moderationVisible.value = false
    await loadMembers()
  } catch (error: unknown) {
    const message = (error as { response?: { data?: { message?: string } } }).response?.data?.message
    ElMessage.error(message || '群管理操作失败')
  } finally {
    moderationBusy.value = false
  }
}

function displayName(row: MemberRow): string {
  const name = [row.first_name, row.last_name].filter(Boolean).join(' ')
  return name || (row.username ? `@${row.username}` : `用户 ${row.telegram_user_id}`)
}

onMounted(loadMembers)
</script>

<template>
  <section class="page-heading">
    <div>
      <div class="eyebrow">TELEGRAM GROUP MEMBERS</div>
      <h1>{{ title }}</h1>
      <p>{{ group?.chat_id }} · 群组成员活动目录</p>
    </div>
    <div class="heading-actions">
      <el-button v-if="canModerate" @click="syncAdministrators">同步群管理员</el-button>
      <el-button @click="router.push('/groups')">返回群组</el-button>
      <el-button @click="loadMembers">刷新</el-button>
    </div>
  </section>

  <el-alert :title="note || '成员目录仅统计机器人已观察到的群内用户，不是 Telegram 实时完整成员名单。'" type="info" :closable="false" show-icon class="mb-20" />

  <el-card shadow="never" class="panel-card">
    <div class="member-toolbar">
      <el-input v-model="search" clearable placeholder="搜索 Telegram ID、用户名或姓名" class="member-search" @keyup.enter="page = 1; loadMembers()" @clear="page = 1; loadMembers()" />
      <el-button type="primary" @click="page = 1; loadMembers()">搜索</el-button>
    </div>
    <el-table :data="rows" v-loading="loading" row-key="telegram_user_id">
      <el-table-column label="群成员" min-width="220">
        <template #default="{ row }">
          <div class="cell-title">{{ displayName(row) }}</div>
          <div class="muted">{{ row.username ? '@' + row.username : '未设置用户名' }}</div>
        </template>
      </el-table-column>
      <el-table-column prop="telegram_user_id" label="Telegram ID" min-width="150" />
      <el-table-column label="账户类型" width="110">
        <template #default="{ row }">
          <el-tag :type="row.is_bot ? 'warning' : 'info'">{{ row.is_bot ? 'Bot' : '用户' }}</el-tag>
        </template>
      </el-table-column>
      <el-table-column label="成员状态" width="120">
        <template #default="{ row }">
          <el-tag :type="row.is_member ? 'success' : 'info'">
            {{ row.membership_verified ? (row.is_member ? '在群中' : '已离群') : (row.is_member ? '已观察' : '未验证') }}
          </el-tag>
        </template>
      </el-table-column>
      <el-table-column label="群内身份" width="120">
        <template #default="{ row }">
          {{ row.membership_verified ? (row.is_admin ? '管理员' : '普通成员') : '未验证' }}
        </template>
      </el-table-column>
      <el-table-column label="可用 U" width="120">
        <template #default="{ row }">{{ row.available ?? '—' }}</template>
      </el-table-column>
      <el-table-column label="冻结 U" width="120">
        <template #default="{ row }">{{ row.frozen ?? '—' }}</template>
      </el-table-column>
      <el-table-column prop="joined_at" label="加入时间" min-width="180" />
      <el-table-column prop="left_at" label="离开时间" min-width="180" />
      <el-table-column prop="first_seen_at" label="首次观察" min-width="180" />
      <el-table-column prop="last_seen_at" label="最近活动" min-width="180" />
      <el-table-column v-if="canModerate" label="群管理" width="100" fixed="right">
        <template #default="{ row }">
          <el-button v-if="!row.is_bot && row.membership_verified" link type="primary" @click="openModeration(row)">管理</el-button>
          <span v-else class="muted">—</span>
        </template>
      </el-table-column>
      <template #empty><el-empty description="暂未观察到成员。用户在群内发送消息或点击机器人按钮后会出现在此目录。" /></template>
    </el-table>
    <div class="table-pagination">
      <el-pagination v-model:current-page="page" :page-size="50" :total="total" layout="total, prev, pager, next" @current-change="loadMembers" />
    </div>
  </el-card>

  <el-dialog v-model="moderationVisible" title="Telegram 群成员管理" width="min(620px, 94vw)">
    <template v-if="selectedMember">
      <p class="mb-3">
        <strong>{{ displayName(selectedMember) }}</strong>
        <span class="muted"> · {{ selectedMember.telegram_user_id }}</span>
      </p>
      <el-form label-position="top">
        <el-form-item label="管理动作">
          <el-select v-model="moderationAction" class="w-full" @change="moderationPermissions = []">
            <el-option label="封禁成员" value="ban" />
            <el-option label="解除封禁" value="unban" />
            <el-option label="限制发言（未勾选的权限将被关闭）" value="restrict" />
            <el-option label="提升为管理员" value="promote" />
            <el-option label="取消管理员" value="demote" />
          </el-select>
        </el-form-item>
        <el-form-item v-if="moderationAction === 'restrict' || moderationAction === 'promote'" :label="moderationAction === 'restrict' ? '允许的操作' : '授予的管理员权限'">
          <el-checkbox-group v-model="moderationPermissions">
            <el-checkbox v-for="option in permissionOptions" :key="option.key" :label="option.key">{{ option.label }}</el-checkbox>
          </el-checkbox-group>
        </el-form-item>
        <el-form-item label="操作原因（10–1000 字）" required>
          <el-input v-model="moderationReason" type="textarea" :rows="3" maxlength="1000" show-word-limit />
        </el-form-item>
      </el-form>
      <el-alert
        v-if="moderationAction === 'ban' || moderationAction === 'promote' || moderationAction === 'demote'"
        title="此操作需要 Bot 在 Telegram 群中具备相应管理员权限；Telegram 未确认时不会在本地假定成功。"
        type="warning"
        :closable="false"
      />
    </template>
    <template #footer>
      <el-button @click="moderationVisible = false">取消</el-button>
      <el-button type="primary" :loading="moderationBusy" :disabled="moderationReason.trim().length < 10" @click="submitModeration">确认操作</el-button>
    </template>
  </el-dialog>
</template>
