<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useRouter } from 'vue-router'
import { ElMessage } from 'element-plus'
import { api } from '../api/client'
import { useAuthStore } from '../stores/auth'

interface CheckSummary {
  scanned?: number
  discrepancies: number
  samples: Record<string, unknown>[]
}
interface ReconciliationReport {
  status: 'clean' | 'attention'
  generated_at: string
  batch_size: number
  discrepancy_count: number
  alert_count: number
  checks: Record<string, CheckSummary>
  alerts: Record<string, number>
}

const auth = useAuthStore()
const router = useRouter()
const report = ref<ReconciliationReport | null>(null)
const loading = ref(false)
const isSuperAdmin = computed(() => Boolean(auth.user?.is_super_admin))
const checkLabels: Record<string, string> = {
  group_wallets: '群内 U 钱包余额',
  service_wallets: 'SaaS 服务钱包余额',
  red_packets: '红包冻结、领取与退款',
  charged_usage_missing_ledger: '已扣费用量缺少账本',
  paid_orders_missing_ledger: '已支付订单缺少入账',
}
const alertLabels: Record<string, string> = {
  telegram_updates_failed: '失败的 Telegram Update',
  telegram_updates_stale_processing: '超时未完成的 Update',
  telegram_outbox_unknown: '发送结果未知的 Outbox',
  telegram_outbox_failed: '发送失败的 Outbox',
  automatic_packet_schedules_paused: '暂停的自动红包计划',
  automatic_packet_runs_failed: '失败的自动红包执行',
  payment_webhook_events_failed: '失败的支付 Webhook',
}
const checkRows = computed(() => Object.entries(report.value?.checks || {}).map(([key, value]) => ({
  key,
  label: checkLabels[key] || key,
  scanned: value.scanned ?? '—',
  discrepancies: value.discrepancies,
  samples: value.samples,
})))
const alertRows = computed(() => Object.entries(report.value?.alerts || {}).map(([key, value]) => ({
  key,
  label: alertLabels[key] || key,
  count: value,
})))

async function runReconciliation(): Promise<void> {
  if (!isSuperAdmin.value) return
  loading.value = true
  try {
    if (!auth.user && auth.isAuthenticated) await auth.loadUser()
    const { data } = await api.get('/admin/operations/reconciliation', { params: { limit: 5000 } })
    report.value = data.data as ReconciliationReport
    if (report.value.status === 'clean') ElMessage.success('账务与运行状态检查完成，未发现差异')
    else ElMessage.warning(`检查完成：发现 ${report.value.discrepancy_count} 项账务差异和 ${report.value.alert_count} 项运行告警`)
  } catch (error: unknown) {
    const message = (error as { response?: { data?: { message?: string } } }).response?.data?.message
    ElMessage.error(message || '对账执行失败')
  } finally {
    loading.value = false
  }
}

onMounted(async () => {
  if (!auth.user && auth.isAuthenticated) await auth.loadUser()
})
</script>

<template>
  <section class="page-heading">
    <div>
      <div class="eyebrow">FINANCIAL INTEGRITY & OPERATIONS</div>
      <h1>账务对账与异常检查</h1>
      <p>只读核对群内 U、SaaS 服务余额、红包结算、充值入账和运行队列。</p>
    </div>
    <div class="heading-actions">
      <el-button @click="router.push('/operations/outbox')">Outbox 异常处理</el-button>
      <el-button type="primary" :loading="loading" :disabled="!isSuperAdmin" @click="runReconciliation">运行对账</el-button>
    </div>
  </section>

  <el-alert
    title="此操作只读取账本和运行状态，不会自动修正余额、补写账本或重发 Telegram 消息。发现差异时应先保留证据并走人工审计流程。"
    type="warning"
    :closable="false"
    show-icon
    class="mb-20"
  />

  <el-empty v-if="!report && !loading" description="点击“运行对账”开始只读检查" />

  <template v-if="report">
    <div class="billing-cards">
      <el-card shadow="never">
        <div class="muted">检查结果</div>
        <div class="billing-stat">
          <el-tag :type="report.status === 'clean' ? 'success' : 'danger'" size="large">
            {{ report.status === 'clean' ? '未发现差异' : '需要处理' }}
          </el-tag>
        </div>
        <div class="muted">{{ report.generated_at }}</div>
      </el-card>
      <el-card shadow="never">
        <div class="muted">账务差异</div>
        <div class="billing-stat">{{ report.discrepancy_count }}</div>
        <div class="muted">钱包、红包和入账核对</div>
      </el-card>
      <el-card shadow="never">
        <div class="muted">运行告警</div>
        <div class="billing-stat">{{ report.alert_count }}</div>
        <div class="muted">Webhook、Outbox 与自动任务</div>
      </el-card>
      <el-card shadow="never">
        <div class="muted">每批扫描记录数</div>
        <div class="billing-stat">{{ report.batch_size }}</div>
        <div class="muted">可通过 API 调整扫描范围</div>
      </el-card>
    </div>

    <el-card shadow="never" class="panel-card">
      <h3 class="section-title">账务完整性检查</h3>
      <el-table :data="checkRows" row-key="key">
        <el-table-column prop="label" label="检查项目" min-width="230" />
        <el-table-column prop="scanned" label="扫描记录" width="120" />
        <el-table-column label="差异数量" width="120">
          <template #default="{ row }">
            <el-tag :type="row.discrepancies === 0 ? 'success' : 'danger'">{{ row.discrepancies }}</el-tag>
          </template>
        </el-table-column>
        <el-table-column label="差异样本" min-width="260">
          <template #default="{ row }">
            <span v-if="!row.samples.length" class="muted">无</span>
            <el-popover v-else placement="left" :width="460" trigger="click">
              <template #reference><el-button link type="primary">查看 {{ row.samples.length }} 条</el-button></template>
              <pre class="reconciliation-sample">{{ JSON.stringify(row.samples, null, 2) }}</pre>
            </el-popover>
          </template>
        </el-table-column>
      </el-table>
    </el-card>

    <el-card shadow="never" class="panel-card">
      <h3 class="section-title">运行告警</h3>
      <el-table :data="alertRows" row-key="key">
        <el-table-column prop="label" label="告警项目" min-width="260" />
        <el-table-column label="数量" width="120">
          <template #default="{ row }">
            <el-tag :type="row.count === 0 ? 'success' : 'warning'">{{ row.count }}</el-tag>
          </template>
        </el-table-column>
      </el-table>
    </el-card>
  </template>
</template>
