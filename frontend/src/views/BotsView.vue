<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { ElMessage, ElMessageBox } from 'element-plus'
import { api } from '../api/client'
import { useAuthStore } from '../stores/auth'

interface BotRow {
  id: number
  tenant_id: number
  bot_username: string
  status: 'active' | 'disabled'
  created_at: string
}

const auth = useAuthStore()
const rows = ref<BotRow[]>([])
const loading = ref(false)
const saving = ref(false)
const dialogVisible = ref(false)
const syncDialogVisible = ref(false)
const syncBot = ref<BotRow | null>(null)
const syncBotToken = ref('')
const syncSaving = ref(false)
const botToken = ref('')
const tenantId = ref<number | undefined>()
const canManage = computed(() => Boolean(auth.user?.is_super_admin || auth.user?.permissions.includes('bots.manage')))

async function loadBots(): Promise<void> {
  loading.value = true
  try {
    if (!auth.user && auth.isAuthenticated) await auth.loadUser()
    const params = auth.user?.is_super_admin && tenantId.value ? { tenant_id: tenantId.value } : {}
    const { data } = await api.get('/admin/bots', { params })
    rows.value = data.data.data as BotRow[]
  } catch (error: unknown) {
    const message = (error as { response?: { data?: { message?: string } } }).response?.data?.message
    ElMessage.error(message || 'Bot 列表加载失败')
  } finally {
    loading.value = false
  }
}

async function provisionBot(): Promise<void> {
  if (!botToken.value.trim()) return
  if (auth.user?.is_super_admin && !tenantId.value) {
    ElMessage.warning('请填写要绑定的租户 ID')
    return
  }

  saving.value = true
  try {
    const payload: { bot_token: string; tenant_id?: number } = { bot_token: botToken.value.trim() }
    if (auth.user?.is_super_admin) payload.tenant_id = tenantId.value as number
    const { data } = await api.post('/admin/bots', payload)
    ElMessage.success(`@${data.data.bot_username} 已完成 Webhook 配置`)
    botToken.value = ''
    dialogVisible.value = false
    await loadBots()
  } catch (error: unknown) {
    const response = (error as { response?: { data?: { message?: string; data?: { id?: number } } } }).response
    ElMessage.error(response?.data?.message || 'Bot 创建失败')
    await loadBots()
  } finally {
    saving.value = false
  }
}

function openSyncWebhook(row: BotRow): void {
  syncBot.value = row
  syncBotToken.value = ''
  syncDialogVisible.value = true
}

async function syncWebhook(): Promise<void> {
  if (!syncBot.value || !syncBotToken.value.trim()) return
  syncSaving.value = true
  try {
    const { data } = await api.post(`/admin/bots/${syncBot.value.id}/sync-webhook`, {
      bot_token: syncBotToken.value.trim(),
    })
    ElMessage.success(data.message || 'Webhook 已更新')
    syncBotToken.value = ''
    syncDialogVisible.value = false
    await loadBots()
  } catch (error: unknown) {
    const response = error as { response?: { data?: { message?: string } } }
    ElMessage.error(response.response?.data?.message || 'Webhook 更新失败')
    await loadBots()
  } finally {
    syncSaving.value = false
  }
}

async function disableBot(row: BotRow): Promise<void> {
  try {
    await ElMessageBox.confirm(`确认在平台侧停用 @${row.bot_username}？`, '停用 Bot', { type: 'warning' })
    await api.post(`/admin/bots/${row.id}/disable`)
    ElMessage.success('Bot 已停用')
    await loadBots()
  } catch (error: unknown) {
    if (error !== 'cancel' && error !== 'close') {
      const message = (error as { response?: { data?: { message?: string } } }).response?.data?.message
      ElMessage.error(message || '停用 Bot 失败')
    }
  }
}

onMounted(loadBots)
</script>

<template>
  <section class="page-heading">
    <div>
      <div class="eyebrow">TELEGRAM INTEGRATION</div>
      <h1>Telegram Bot</h1>
      <p>验证 Bot Token、配置 Webhook，并管理租户机器人。</p>
    </div>
    <el-button v-if="canManage" type="primary" @click="dialogVisible = true">添加 Bot</el-button>
  </section>

  <el-alert
    title="Bot Token 只在提交时发送并加密存储，列表不会返回 Token 或 Webhook 密钥。新 Bot 会订阅成员加入/离开事件；已有 Bot 需重新输入 Token 更新 Webhook。更新结果不确定时，Bot 会保持停用状态。"
    type="info"
    :closable="false"
    show-icon
    class="mb-20"
  />

  <el-card shadow="never" class="panel-card">
    <el-table :data="rows" v-loading="loading" row-key="id">
      <el-table-column prop="id" label="Bot ID" width="100" />
      <el-table-column prop="tenant_id" label="租户 ID" width="110" />
      <el-table-column label="机器人" min-width="190">
        <template #default="{ row }">{{ '@' + row.bot_username }}</template>
      </el-table-column>
      <el-table-column label="状态" width="130">
        <template #default="{ row }">
          <el-tag :type="row.status === 'active' ? 'success' : 'info'">
            {{ row.status === 'active' ? '运行中' : '已停用' }}
          </el-tag>
        </template>
      </el-table-column>
      <el-table-column prop="created_at" label="创建时间" min-width="190" />
      <el-table-column label="操作" width="190" fixed="right">
        <template #default="{ row }">
          <el-button v-if="canManage" type="primary" link @click="openSyncWebhook(row)">更新 Webhook</el-button>
          <el-button v-if="canManage && row.status === 'active'" type="danger" link @click="disableBot(row)">停用</el-button>
        </template>
      </el-table-column>
      <template #empty>
        <el-empty description="当前租户还没有 Bot" />
      </template>
    </el-table>
  </el-card>

  <el-dialog v-model="syncDialogVisible" title="更新 Bot Webhook" width="min(520px, 92vw)">
    <el-alert
      title="将轮换 Webhook 密钥并启用 chat_member / my_chat_member 更新。若 Telegram 返回结果不确定，Bot 会保持停用，需再次核实并重试。"
      type="warning"
      :closable="false"
      show-icon
      class="mb-20"
    />
    <el-form label-position="top">
      <el-form-item label="当前 Bot Token">
        <el-input v-model="syncBotToken" type="password" show-password autocomplete="off" placeholder="重新输入当前 BotFather Token" />
      </el-form-item>
    </el-form>
    <template #footer>
      <el-button @click="syncDialogVisible = false">取消</el-button>
      <el-button type="primary" :loading="syncSaving" :disabled="syncBotToken.trim().length < 20" @click="syncWebhook">验证并更新 Webhook</el-button>
    </template>
  </el-dialog>

  <el-dialog v-model="dialogVisible" title="添加 Telegram Bot" width="min(520px, 92vw)">
    <el-form label-position="top" @submit.prevent="provisionBot">
      <el-form-item v-if="auth.user?.is_super_admin" label="租户 ID">
        <el-input-number v-model="tenantId" :min="1" :precision="0" controls-position="right" class="full-width" />
      </el-form-item>
      <el-form-item label="BotFather Token">
        <el-input v-model="botToken" type="password" show-password autocomplete="off" placeholder="输入 BotFather 提供的 Token" />
      </el-form-item>
    </el-form>
    <template #footer>
      <el-button @click="dialogVisible = false">取消</el-button>
      <el-button type="primary" :loading="saving" :disabled="botToken.trim().length < 20" @click="provisionBot">验证并配置 Webhook</el-button>
    </template>
  </el-dialog>
</template>
