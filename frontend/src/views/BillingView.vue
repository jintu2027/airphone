<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { ElMessage } from 'element-plus'
import { useRouter } from 'vue-router'
import { api } from '../api/client'
import { useAuthStore } from '../stores/auth'

interface BillingOverview {
  tenant_id: number
  service_wallet: { currency: string; balance: string; status: string }
  subscription: { subscription_status: string; plan_code: string; plan_name: string; starts_at: string; ends_at: string | null } | null
  usage: { event_count: number; charged_amount: string; unpriced_count: number; insufficient_count: number }
  accounting_boundary: string
}
interface LedgerRow {
  id: number; entry_type: string; amount_delta: string; balance_after: string
  description: string | null; idempotency_key: string; created_at: string
}
interface UsageRow {
  id: number; meter_code: string; quantity: string; unit_price: string | null
  amount: string; status: string; source_type: string | null; source_id: string | null; created_at: string
}
interface PaymentRow {
  id: number; order_number: string; amount: string; currency: string; provider: string
  status: string; created_at: string; paid_at: string | null
}

const auth = useAuthStore()
const router = useRouter()
const isSuperAdmin = computed(() => Boolean(auth.user?.is_super_admin))
const tenantId = ref<number | undefined>()
const overview = ref<BillingOverview | null>(null)
const ledger = ref<LedgerRow[]>([])
const usage = ref<UsageRow[]>([])
const payments = ref<PaymentRow[]>([])
const loading = ref(false)
const ledgerPage = ref(1)
const usagePage = ref(1)
const ledgerTotal = ref(0)
const usageTotal = ref(0)
const paymentsPage = ref(1)
const paymentsTotal = ref(0)
const activeTab = ref('ledger')
const topupDialog = ref(false)
const topupAmount = ref('20.00')
const topupLoading = ref(false)
const retryingUsageId = ref<number | null>(null)
const topupIdempotencyKey = ref('')
const canTopup = computed(() => Boolean(auth.user?.is_super_admin || auth.user?.permissions.includes('billing.manage')))

function openTopup(): void {
  topupAmount.value = '20.00'
  topupIdempotencyKey.value = crypto.randomUUID()
  topupDialog.value = true
}

async function createTopup(): Promise<void> {
  if (!topupIdempotencyKey.value || !/^\d+(\.\d{1,2})?$/.test(topupAmount.value)) return
  topupLoading.value = true
  try {
    const payload: Record<string, unknown> = { amount: topupAmount.value }
    if (isSuperAdmin.value) payload.tenant_id = tenantId.value
    const { data } = await api.post('/admin/billing/topups', payload, {
      headers: { 'Idempotency-Key': topupIdempotencyKey.value },
    })
    topupDialog.value = false
    window.location.assign(data.data.checkout_url as string)
  } catch (error: unknown) {
    const message = (error as { response?: { data?: { message?: string } } }).response?.data?.message
    ElMessage.error(message || '创建充值订单失败；如请求结果不确定，请保留本次页面并使用相同请求重试')
  } finally {
    topupLoading.value = false
  }
}

async function retryUsage(row: UsageRow): Promise<void> {
  retryingUsageId.value = row.id
  try {
    const payload: Record<string, unknown> = {}
    if (isSuperAdmin.value) payload.tenant_id = tenantId.value
    const { data } = await api.post(`/admin/billing/usage/${row.id}/retry`, payload)
    ElMessage.success(data.message || '用量事件已成功补扣费')
  } catch (error: unknown) {
    const response = error as { response?: { status?: number; data?: { message?: string } } }
    const message = response.response?.data?.message
    if (response.response?.status === 409) ElMessage.warning(message || '服务余额仍不足，本次未扣费')
    else ElMessage.error(message || '重试用量扣费失败')
  } finally {
    retryingUsageId.value = null
    await load()
  }
}

async function load(): Promise<void> {
  if (isSuperAdmin.value && !tenantId.value) {
    overview.value = null
    ledger.value = []
    usage.value = []
    return
  }
  loading.value = true
  try {
    if (!auth.user && auth.isAuthenticated) await auth.loadUser()
    const params: Record<string, number> = {}
    if (isSuperAdmin.value && tenantId.value) params.tenant_id = tenantId.value
    const [overviewResponse, ledgerResponse, usageResponse, paymentsResponse] = await Promise.all([
      api.get('/admin/billing/overview', { params }),
      api.get('/admin/billing/ledger', { params: { ...params, page: ledgerPage.value } }),
      api.get('/admin/billing/usage', { params: { ...params, page: usagePage.value } }),
      api.get('/admin/billing/payments', { params: { ...params, page: paymentsPage.value } }),
    ])
    overview.value = overviewResponse.data.data as BillingOverview
    ledger.value = ledgerResponse.data.data.data as LedgerRow[]
    ledgerTotal.value = ledgerResponse.data.data.total as number
    usage.value = usageResponse.data.data.data as UsageRow[]
    usageTotal.value = usageResponse.data.data.total as number
    payments.value = paymentsResponse.data.data.data as PaymentRow[]
    paymentsTotal.value = paymentsResponse.data.data.total as number
  } catch (error: unknown) {
    const message = (error as { response?: { data?: { message?: string } } }).response?.data?.message
    ElMessage.error(message || 'SaaS 计费数据加载失败')
  } finally {
    loading.value = false
  }
}

const entryLabels: Record<string, string> = { topup: '充值', refund: '退款', adjustment: '调整', usage: '用量扣费' }
const usageLabels: Record<string, string> = { charged: '已扣费', insufficient_balance: '余额不足', unpriced: '未配置费率', reversed: '已冲正' }
const paymentLabels: Record<string, string> = { pending: '待支付', paid: '已支付', failed: '支付失败', cancelled: '已取消', refunded: '已退款' }

onMounted(async () => {
  if (!auth.user && auth.isAuthenticated) await auth.loadUser()
  if (!isSuperAdmin.value) await load()
})
</script>

<template>
  <section class="page-heading">
    <div>
      <div class="eyebrow">SAAS SERVICE BILLING</div>
      <h1>服务余额与用量</h1>
      <p>查看 SaaS 服务余额、订阅套餐、用量事件和独立服务账本。</p>
    </div>
    <div class="heading-actions">
      <el-input-number v-if="isSuperAdmin" v-model="tenantId" :min="1" :precision="0" placeholder="租户 ID" controls-position="right" />
      <el-button v-if="isSuperAdmin" @click="router.push('/billing/plans')">套餐与费率</el-button>
      <el-button v-if="canTopup && (!isSuperAdmin || tenantId)" type="primary" @click="openTopup">充值服务余额</el-button>
      <el-button v-if="isSuperAdmin" type="primary" @click="load">加载租户</el-button>
      <el-button @click="load">刷新</el-button>
    </div>
  </section>

  <el-alert
    title="SaaS 服务余额与 Telegram 群内 U 余额是两套完全独立的账本。当前已实现计费底层和查询；Stripe Checkout 与签名 Webhook 已接入；正式使用仍需配置密钥并完成真实支付验收。未配置费率的用量只记录、不扣款；余额不足事件可在充值后重试。"
    type="warning"
    :closable="false"
    show-icon
    class="mb-20"
  />

  <template v-if="overview">
    <div class="billing-cards" v-loading="loading">
      <el-card shadow="never" class="billing-balance-card">
        <div class="muted">SaaS 服务余额</div>
        <div class="billing-amount">{{ overview.service_wallet.currency }} {{ overview.service_wallet.balance }}</div>
        <el-tag :type="overview.service_wallet.status === 'active' ? 'success' : 'danger'">{{ overview.service_wallet.status === 'active' ? '可用' : '已冻结' }}</el-tag>
      </el-card>
      <el-card shadow="never">
        <div class="muted">当前套餐</div>
        <div class="billing-stat">{{ overview.subscription?.plan_name || '未订阅' }}</div>
        <div class="muted">{{ overview.subscription?.subscription_status || '—' }}</div>
      </el-card>
      <el-card shadow="never">
        <div class="muted">累计用量扣费</div>
        <div class="billing-stat">{{ overview.service_wallet.currency }} {{ overview.usage.charged_amount }}</div>
        <div class="muted">{{ overview.usage.event_count }} 条用量事件</div>
      </el-card>
      <el-card shadow="never">
        <div class="muted">待处理用量</div>
        <div class="billing-stat">{{ overview.usage.insufficient_count + overview.usage.unpriced_count }}</div>
        <div class="muted">余额不足 {{ overview.usage.insufficient_count }} · 未定价 {{ overview.usage.unpriced_count }}</div>
      </el-card>
    </div>

    <el-card shadow="never" class="panel-card">
      <el-tabs v-model="activeTab">
        <el-tab-pane label="服务账本" name="ledger">
          <el-table :data="ledger" v-loading="loading" row-key="id">
            <el-table-column prop="id" label="流水 ID" width="100" />
            <el-table-column label="类型" width="120">
              <template #default="{ row }">{{ entryLabels[row.entry_type] || row.entry_type }}</template>
            </el-table-column>
            <el-table-column label="变动金额" width="150">
              <template #default="{ row }">
                <span :class="row.amount_delta.startsWith('-') ? 'amount-negative' : 'amount-positive'">{{ row.amount_delta }}</span>
              </template>
            </el-table-column>
            <el-table-column prop="balance_after" label="变动后余额" width="150" />
            <el-table-column prop="description" label="说明" min-width="180" />
            <el-table-column prop="created_at" label="时间" min-width="180" />
            <template #empty><el-empty description="暂无服务账本流水" /></template>
          </el-table>
          <div class="table-pagination">
            <el-pagination v-model:current-page="ledgerPage" :page-size="50" :total="ledgerTotal" layout="total, prev, pager, next" @current-change="load" />
          </div>
        </el-tab-pane>
        <el-tab-pane label="用量明细" name="usage">
          <el-table :data="usage" v-loading="loading" row-key="id">
            <el-table-column prop="id" label="事件 ID" width="100" />
            <el-table-column prop="meter_code" label="计量项目" min-width="160" />
            <el-table-column prop="quantity" label="数量" width="120" />
            <el-table-column prop="unit_price" label="单价" width="130" />
            <el-table-column prop="amount" label="金额" width="130" />
            <el-table-column label="状态" width="130">
              <template #default="{ row }">
                <el-tag :type="row.status === 'charged' ? 'success' : row.status === 'insufficient_balance' ? 'danger' : 'warning'">{{ usageLabels[row.status] || row.status }}</el-tag>
              </template>
            </el-table-column>
            <el-table-column prop="created_at" label="记录时间" min-width="180" />
            <el-table-column label="操作" width="120" fixed="right">
              <template #default="{ row }">
                <el-button
                  v-if="row.status === 'insufficient_balance' && canTopup"
                  type="primary"
                  link
                  :loading="retryingUsageId === row.id"
                  @click="retryUsage(row)"
                >重试扣费</el-button>
                <span v-else class="muted">—</span>
              </template>
            </el-table-column>
            <template #empty><el-empty description="暂无用量事件" /></template>
          </el-table>
          <div class="table-pagination">
            <el-pagination v-model:current-page="usagePage" :page-size="50" :total="usageTotal" layout="total, prev, pager, next" @current-change="load" />
          </div>
        </el-tab-pane>
        <el-tab-pane label="充值订单" name="payments">
          <el-table :data="payments" v-loading="loading" row-key="id">
            <el-table-column prop="order_number" label="订单号" min-width="230" />
            <el-table-column label="金额" width="140">
              <template #default="{ row }">{{ row.currency }} {{ row.amount }}</template>
            </el-table-column>
            <el-table-column prop="provider" label="支付渠道" width="110" />
            <el-table-column label="状态" width="110">
              <template #default="{ row }">
                <el-tag :type="row.status === 'paid' ? 'success' : row.status === 'failed' ? 'danger' : 'warning'">{{ paymentLabels[row.status] || row.status }}</el-tag>
              </template>
            </el-table-column>
            <el-table-column prop="created_at" label="创建时间" min-width="180" />
            <el-table-column prop="paid_at" label="支付时间" min-width="180" />
            <template #empty><el-empty description="暂无充值订单" /></template>
          </el-table>
          <div class="table-pagination">
            <el-pagination v-model:current-page="paymentsPage" :page-size="25" :total="paymentsTotal" layout="total, prev, pager, next" @current-change="load" />
          </div>
        </el-tab-pane>
      </el-tabs>
    </el-card>
  </template>
  <el-empty v-else-if="!loading" :description="isSuperAdmin ? '请输入租户 ID 并加载计费数据' : '暂无计费账户'" />

  <el-dialog v-model="topupDialog" title="充值 SaaS 服务余额" width="min(460px, 94vw)">
    <el-alert title="支付成功后，只有经过 Stripe 签名验证的 Webhook 才会增加服务余额。群内 U 不会因本次充值发生变化。" type="info" :closable="false" show-icon class="mb-20" />
    <el-form label-position="top">
      <el-form-item label="充值金额（USD）">
        <el-input v-model="topupAmount" placeholder="最低 5.00，最高 10,000.00" />
      </el-form-item>
    </el-form>
    <template #footer>
      <el-button @click="topupDialog = false">取消</el-button>
      <el-button type="primary" :loading="topupLoading" @click="createTopup">前往 Stripe 安全支付</el-button>
    </template>
  </el-dialog>
</template>
