<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { ElMessage } from 'element-plus'
import { api } from '../api/client'

interface OutboxRow {
  id: number
  tenant_id: number
  tenant_name: string
  bot_username: string
  method: string
  status: 'pending' | 'sending' | 'sent' | 'unknown' | 'failed'
  attempts: number
  available_at: string
  sent_at: string | null
  last_error: string | null
  created_at: string
  chat_id: string | null
  text_preview: string
  manually_resent_as: number | null
  resent_at: string | null
}

const rows = ref<OutboxRow[]>([])
const loading = ref(false)
const resending = ref(false)
const page = ref(1)
const total = ref(0)
const statusFilter = ref('')
const selected = ref<OutboxRow | null>(null)
const dialogVisible = ref(false)
const confirmedNotDelivered = ref(false)
const reason = ref('')

const statusOptions = [
  { label: '全部状态', value: '' },
  { label: '结果未知', value: 'unknown' },
  { label: '发送失败', value: 'failed' },
  { label: '等待发送', value: 'pending' },
  { label: '发送中', value: 'sending' },
  { label: '已发送', value: 'sent' },
]

function statusLabel(status: string): string {
  return ({
    pending: '等待发送',
    sending: '发送中',
    sent: '已发送',
    unknown: '结果未知',
    failed: '明确失败',
  } as Record<string, string>)[status] || status
}

function statusType(status: string): 'success' | 'warning' | 'danger' | 'info' {
  if (status === 'sent') return 'success'
  if (status === 'unknown' || status === 'sending') return 'warning'
  if (status === 'failed') return 'danger'
  return 'info'
}

async function loadRows(): Promise<void> {
  loading.value = true
  try {
    const params: Record<string, string | number> = { page: page.value }
    if (statusFilter.value) params.status = statusFilter.value
    const { data } = await api.get('/admin/outbox', { params })
    rows.value = data.data.data as OutboxRow[]
    total.value = Number(data.data.total || 0)
  } catch (error: unknown) {
    const message = (error as { response?: { data?: { message?: string } } }).response?.data?.message
    ElMessage.error(message || 'Outbox 列表加载失败')
  } finally {
    loading.value = false
  }
}

function openResend(row: OutboxRow): void {
  selected.value = row
  confirmedNotDelivered.value = false
  reason.value = ''
  dialogVisible.value = true
}

async function submitResend(): Promise<void> {
  if (!selected.value || !confirmedNotDelivered.value || reason.value.trim().length < 10) {
    ElMessage.warning('请先确认原消息未送达，并填写至少 10 个字符的核实原因')
    return
  }

  resending.value = true
  try {
    const { data } = await api.post('/admin/outbox/' + selected.value.id + '/resend', {
      confirmed_not_delivered: true,
      reason: reason.value.trim(),
    })
    ElMessage.success(data.message || '人工重发任务已排队')
    dialogVisible.value = false
    await loadRows()
  } catch (error: unknown) {
    const message = (error as { response?: { data?: { message?: string } } }).response?.data?.message
    ElMessage.error(message || '人工重发任务创建失败')
  } finally {
    resending.value = false
  }
}

onMounted(loadRows)
</script>

<template>
  <section class="page-heading">
    <div>
      <div class="eyebrow">TELEGRAM DELIVERY OPERATIONS</div>
      <h1>Telegram Outbox 异常处理</h1>
      <p>检查待发送、发送中、结果未知和明确失败的群消息。</p>
    </div>
    <el-button type="primary" :loading="loading" @click="loadRows">刷新列表</el-button>
  </section>

  <el-alert
    title="结果未知不等于发送失败。Telegram 请求超时后，消息可能已经送达。必须先到 Telegram 群内核实原消息确实未出现，再申请人工重发；系统不会自动重发 unknown 记录。"
    type="warning"
    :closable="false"
    show-icon
    class="mb-20"
  />

  <el-card shadow="never" class="panel-card">
    <div class="flex items-center gap-3 mb-4">
      <el-select v-model="statusFilter" style="width: 180px" @change="page = 1; loadRows()">
        <el-option v-for="option in statusOptions" :key="option.value" :label="option.label" :value="option.value" />
      </el-select>
      <el-button @click="loadRows">查询</el-button>
    </div>

    <el-table :data="rows" v-loading="loading" row-key="id">
      <el-table-column prop="id" label="ID" width="90" />
      <el-table-column label="租户 / Bot" min-width="190">
        <template #default="{ row }">
          <div>{{ row.tenant_name }} #{{ row.tenant_id }}</div>
          <div class="muted">{{ row.bot_username }}</div>
        </template>
      </el-table-column>
      <el-table-column prop="chat_id" label="Chat ID" min-width="150" />
      <el-table-column prop="method" label="方法" width="130" />
      <el-table-column label="状态" width="120">
        <template #default="{ row }">
          <el-tag :type="statusType(row.status)">{{ statusLabel(row.status) }}</el-tag>
        </template>
      </el-table-column>
      <el-table-column prop="attempts" label="尝试次数" width="100" />
      <el-table-column label="消息内容" min-width="240">
        <template #default="{ row }">{{ row.text_preview || '（无文本内容）' }}</template>
      </el-table-column>
      <el-table-column label="最近错误" min-width="220">
        <template #default="{ row }">{{ row.last_error || '—' }}</template>
      </el-table-column>
      <el-table-column prop="created_at" label="创建时间" min-width="180" />
      <el-table-column label="操作" width="150" fixed="right">
        <template #default="{ row }">
          <template v-if="row.manually_resent_as">
            <el-tag type="info">已重发至 #{{ row.manually_resent_as }}</el-tag>
          </template>
          <el-button v-else-if="row.status === 'unknown' || row.status === 'failed'" link type="warning" @click="openResend(row)">人工核实重发</el-button>
          <span v-else class="muted">无需操作</span>
        </template>
      </el-table-column>
      <template #empty><el-empty description="没有匹配的 Outbox 记录" /></template>
    </el-table>

    <div class="table-pagination">
      <el-pagination v-model:current-page="page" :page-size="50" :total="total" layout="total, prev, pager, next" @current-change="loadRows" />
    </div>
  </el-card>

  <el-dialog v-model="dialogVisible" title="人工重发确认" width="min(560px, 94vw)">
    <template v-if="selected">
      <el-alert
        title="请先在 Telegram 群内核实原消息确实未送达。重发会创建一条新的 Outbox 记录；如果原消息其实已送达，可能造成群内重复消息。"
        type="error"
        :closable="false"
        class="mb-4"
      />
      <p class="mb-2">原始 Outbox：#{{ selected.id }} · {{ statusLabel(selected.status) }}</p>
      <p class="mb-3 muted">{{ selected.bot_username }} · {{ selected.chat_id }}</p>
      <el-checkbox v-model="confirmedNotDelivered">我已检查 Telegram 群，确认原消息没有送达。</el-checkbox>
      <el-form label-position="top" class="mt-4">
        <el-form-item label="核实过程与重发原因（10–1000 字）" required>
          <el-input v-model="reason" type="textarea" :rows="4" maxlength="1000" show-word-limit />
        </el-form-item>
      </el-form>
    </template>
    <template #footer>
      <el-button @click="dialogVisible = false">取消</el-button>
      <el-button type="danger" :loading="resending" :disabled="!confirmedNotDelivered || reason.trim().length < 10" @click="submitResend">确认创建新 Outbox</el-button>
    </template>
  </el-dialog>
</template>

<style scoped>
.muted {
  color: var(--el-text-color-secondary);
  font-size: 12px;
}
</style>
