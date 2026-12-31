<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { ElMessage, ElMessageBox } from 'element-plus'
import { useRouter } from 'vue-router'
import { api } from '../api/client'
import { useAuthStore } from '../stores/auth'

interface GroupRow {
  id: number
  tenant_id: number
  bot_id: number
  chat_id: string
  title: string
  status: 'active' | 'disabled'
  bound_at: string
  bot_username: string
  wallet_users: number
  observed_members: number
  active_members: number
  bot_member_status: string
}

const auth = useAuthStore()
const router = useRouter()
const rows = ref<GroupRow[]>([])
const loading = ref(false)
const page = ref(1)
const total = ref(0)
const tenantFilter = ref<number | undefined>()
const canManage = computed(() => Boolean(auth.user?.is_super_admin || auth.user?.permissions.includes('groups.manage')))

async function loadGroups(): Promise<void> {
  loading.value = true
  try {
    if (!auth.user && auth.isAuthenticated) await auth.loadUser()
    const params: Record<string, number> = { page: page.value }
    if (auth.user?.is_super_admin && tenantFilter.value) params.tenant_id = tenantFilter.value
    const { data } = await api.get('/admin/groups', { params })
    rows.value = data.data.data as GroupRow[]
    total.value = data.data.total as number
  } catch (error: unknown) {
    const message = (error as { response?: { data?: { message?: string } } }).response?.data?.message
    ElMessage.error(message || '群组列表加载失败')
  } finally {
    loading.value = false
  }
}

async function setStatus(row: GroupRow, status: 'active' | 'disabled'): Promise<void> {
  const action = status === 'active' ? '恢复' : '停用'
  try {
    await ElMessageBox.confirm(`确认${action}群组「${row.title || row.chat_id}」？`, `${action}群组`, { type: 'warning' })
    await api.patch(`/admin/groups/${row.id}/status`, { status })
    ElMessage.success(`群组已${action}`)
    await loadGroups()
  } catch (error: unknown) {
    if (error !== 'cancel' && error !== 'close') {
      const message = (error as { response?: { data?: { message?: string } } }).response?.data?.message
      ElMessage.error(message || `群组${action}失败`)
    }
  }
}

onMounted(loadGroups)
</script>

<template>
  <section class="page-heading">
    <div>
      <div class="eyebrow">TELEGRAM GROUPS</div>
      <h1>群组管理</h1>
      <p>查看已绑定群组、所属 Bot 和平台记账用户数量。</p>
    </div>
    <div v-if="auth.user?.is_super_admin" class="heading-actions">
      <el-input-number v-model="tenantFilter" :min="1" :precision="0" placeholder="租户 ID" controls-position="right" />
      <el-button @click="page = 1; loadGroups()">筛选</el-button>
    </div>
  </section>

  <el-alert
    title="停用群组后，机器人将不再接受该群组的红包命令。此操作不会删除钱包、红包记录或账务流水。"
    type="info"
    :closable="false"
    show-icon
    class="mb-20"
  />

  <el-card shadow="never" class="panel-card">
    <el-table :data="rows" v-loading="loading" row-key="id">
      <el-table-column prop="id" label="群组 ID" width="100" />
      <el-table-column label="群组" min-width="200">
        <template #default="{ row }">
          <div class="cell-title">{{ row.title || '未命名群组' }}</div>
          <div class="muted">{{ row.chat_id }}</div>
        </template>
      </el-table-column>
      <el-table-column prop="tenant_id" label="租户 ID" width="100" />
      <el-table-column label="绑定 Bot" min-width="150">
        <template #default="{ row }">{{ '@' + row.bot_username }}</template>
      </el-table-column>
      <el-table-column prop="active_members" label="当前在群成员" width="130" />
      <el-table-column prop="observed_members" label="历史观察用户" width="130" />
      <el-table-column label="Bot 群内状态" width="130">
        <template #default="{ row }">
          <el-tag :type="['left', 'kicked'].includes(row.bot_member_status) ? 'danger' : row.bot_member_status === 'unknown' ? 'info' : 'success'">
            {{ row.bot_member_status || 'unknown' }}
          </el-tag>
        </template>
      </el-table-column>
      <el-table-column prop="wallet_users" label="有钱包用户" width="110" />
      <el-table-column label="状态" width="110">
        <template #default="{ row }">
          <el-tag :type="row.status === 'active' ? 'success' : 'info'">
            {{ row.status === 'active' ? '运行中' : '已停用' }}
          </el-tag>
        </template>
      </el-table-column>
      <el-table-column prop="bound_at" label="绑定时间" min-width="180" />
      <el-table-column label="操作" width="110" fixed="right">
        <template #default="{ row }">
          <el-button type="primary" link @click="router.push(`/groups/${row.id}/members`)">成员</el-button>
          <el-button v-if="canManage && row.status === 'active'" type="danger" link @click="setStatus(row, 'disabled')">停用</el-button>
          <el-button v-else-if="canManage" type="primary" link @click="setStatus(row, 'active')">恢复</el-button>
          <span v-else class="muted">只读</span>
        </template>
      </el-table-column>
      <template #empty>
        <el-empty description="暂无已绑定群组，请先在 Telegram 群内执行 /bind" />
      </template>
    </el-table>
    <div class="table-pagination">
      <el-pagination
        v-model:current-page="page"
        :page-size="25"
        :total="total"
        layout="total, prev, pager, next"
        @current-change="loadGroups"
      />
    </div>
  </el-card>
</template>
