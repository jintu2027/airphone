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
      <template #empty><el-empty description="暂未观察到成员。用户在群内发送消息或点击机器人按钮后会出现在此目录。" /></template>
    </el-table>
    <div class="table-pagination">
      <el-pagination v-model:current-page="page" :page-size="50" :total="total" layout="total, prev, pager, next" @current-change="loadMembers" />
    </div>
  </el-card>
</template>
