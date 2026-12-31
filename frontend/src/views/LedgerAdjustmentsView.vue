<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { ElMessage, ElMessageBox } from 'element-plus'
import { api } from '../api/client'
import { useAuthStore } from '../stores/auth'

interface AdjustmentRequest {
  id: number
  tenant_id: number
  wallet_type: 'group_u' | 'service'
  wallet_id: number
  amount_delta: string | null
  available_delta: string | null
  frozen_delta: string | null
  reason: string
  evidence_ref: string | null
  idempotency_key: string
  status: 'pending' | 'applied' | 'rejected'
  requested_by: number
  approved_by: number | null
  created_at: string
}
interface AuditResult {
  valid: boolean
  scanned: number
  broken_event_id: number | null
  reason: string | null
}

const auth = useAuthStore()
const rows = ref<AdjustmentRequest[]>([])
const loading = ref(false)
const submitting = ref(false)
const verifying = ref(false)
const auditResult = ref<AuditResult | null>(null)
const statusFilter = ref('pending')
const dialogVisible = ref(false)
const isSuperAdmin = computed(() => Boolean(auth.user?.is_super_admin))
const form = reactive({
  tenant_id: 0,
  wallet_type: 'group_u' as 'group_u' | 'service',
  wallet_id: 0,
  amount_delta: '',
  available_delta: '',
  frozen_delta: '0.0000',
  reason: '',
  evidence_ref: '',
  idempotency_key: '',
})

function newIdempotencyKey(): string {
  return `adjust-${Date.now()}-${Math.random().toString(36).slice(2, 10)}`
}

function resetForm(): void {
  form.tenant_id = 0
  form.wallet_type = 'group_u'
  form.wallet_id = 0
  form.amount_delta = ''
  form.available_delta = ''
  form.frozen_delta = '0.0000'
  form.reason = ''
  form.evidence_ref = ''
  form.idempotency_key = newIdempotencyKey()
}

async function loadRequests(): Promise<void> {
  if (!isSuperAdmin.value) return
  loading.value = true
  try {
    const params = statusFilter.value ? { status: statusFilter.value } : {}
    const { data } = await api.get('/admin/operations/ledger-adjustments', { params })
    rows.value = data.data as AdjustmentRequest[]
  } catch (error: unknown) {
    const message = (error as { response?: { data?: { message?: string } } }).response?.data?.message
    ElMessage.error(message || '调整申请加载失败')
  } finally {
    loading.value = false
  }
}

async function submitRequest(): Promise<void> {
  if (!isSuperAdmin.value) return
  if (!form.tenant_id || !form.wallet_id || form.reason.trim().length < 10) {
    ElMessage.warning('请填写租户 ID、钱包 ID 和至少 10 个字符的调整原因')
    return
  }
  if (form.wallet_type === 'group_u' && !form.available_delta && !form.frozen_delta) {
    ElMessage.warning('群 U 钱包至少需要填写一项调整金额')
    return
  }
  if (form.wallet_type === 'service' && !form.amount_delta) {
    ElMessage.warning('SaaS 服务钱包必须填写调整金额')
    return
  }

  submitting.value = true
  try {
    const payload = {
      tenant_id: form.tenant_id,
      wallet_type: form.wallet_type,
      wallet_id: form.wallet_id,
      amount_delta: form.wallet_type === 'service' ? form.amount_delta : null,
      available_delta: form.wallet_type === 'group_u' ? (form.available_delta || '0.0000') : null,
      frozen_delta: form.wallet_type === 'group_u' ? (form.frozen_delta || '0.0000') : null,
      reason: form.reason.trim(),
      evidence_ref: form.evidence_ref.trim() || null,
      idempotency_key: form.idempotency_key,
    }
    await api.post('/admin/operations/ledger-adjustments', payload)
    ElMessage.success('调整申请已提交，等待另一位平台管理员审批')
    dialogVisible.value = false
    resetForm()
    await loadRequests()
  } catch (error: unknown) {
    const message = (error as { response?: { data?: { message?: string } } }).response?.data?.message
    ElMessage.error(message || '调整申请提交失败')
  } finally {
    submitting.value = false
  }
}

async function approveRequest(row: AdjustmentRequest): Promise<void> {
  try {
    await ElMessageBox.confirm(
      `确认审批调整申请 #${row.id}？此操作会更新钱包并写入正式账本，且不可直接撤销。`,
      '双人审批确认',
      { type: 'warning', confirmButtonText: '批准并入账', cancelButtonText: '取消' },
    )
    await api.post(`/admin/operations/ledger-adjustments/${row.id}/approve`)
    ElMessage.success('调整已审批并写入账本')
    await loadRequests()
  } catch (error: unknown) {
    if (error === 'cancel' || error === 'close') return
    const message = (error as { response?: { data?: { message?: string } } }).response?.data?.message
    ElMessage.error(message || '审批失败')
  }
}

async function rejectRequest(row: AdjustmentRequest): Promise<void> {
  try {
    const result = await ElMessageBox.prompt('请输入至少 10 个字符的拒绝原因', `拒绝调整申请 #${row.id}`, {
      inputType: 'textarea',
      inputValidator: (value: string) => value.trim().length >= 10 || '拒绝原因至少需要 10 个字符',
      confirmButtonText: '确认拒绝',
      cancelButtonText: '取消',
    })
    await api.post(`/admin/operations/ledger-adjustments/${row.id}/reject`, { reason: result.value })
    ElMessage.success('申请已拒绝并记录审计事件')
    await loadRequests()
  } catch (error: unknown) {
    if (error === 'cancel' || error === 'close') return
    const message = (error as { response?: { data?: { message?: string } } }).response?.data?.message
    ElMessage.error(message || '拒绝操作失败')
  }
}

async function verifyAuditChain(): Promise<void> {
  if (!isSuperAdmin.value) return
  verifying.value = true
  try {
    const { data } = await api.get('/admin/operations/audit-chain/verify')
    auditResult.value = data.data as AuditResult
    if (auditResult.value.valid) ElMessage.success(`审计链验证通过，共检查 ${auditResult.value.scanned} 条事件`)
    else ElMessage.error(`审计链异常：${auditResult.value.reason || '未知错误'}`)
  } catch (error: unknown) {
    const message = (error as { response?: { data?: { message?: string } } }).response?.data?.message
    ElMessage.error(message || '审计链验证失败')
  } finally {
    verifying.value = false
  }
}

function formatWalletType(value: string): string {
  return value === 'group_u' ? '群 U 钱包' : 'SaaS 服务钱包'
}

function formatDelta(row: AdjustmentRequest): string {
  if (row.wallet_type === 'service') return `余额 ${row.amount_delta}`
  return `可用 ${row.available_delta || '0.0000'} / 冻结 ${row.frozen_delta || '0.0000'}`
}

onMounted(async () => {
  if (!auth.user && auth.isAuthenticated) await auth.loadUser()
  resetForm()
  await loadRequests()
})
</script>

<template>
  <section class="page-heading">
    <div>
      <div class="eyebrow">DUAL CONTROL & AUDIT</div>
      <h1>账务调整与双人审批</h1>
      <p>先提交带证据的调整申请，再由另一位平台超级管理员审批；审批后才会修改钱包并写入账本。</p>
    </div>
    <div class="flex gap-2">
      <el-button :loading="verifying" @click="verifyAuditChain">验证审计链</el-button>
      <el-button type="primary" @click="dialogVisible = true">新建调整申请</el-button>
    </div>
  </section>

  <el-alert
    title="审计哈希链具备篡改检测能力，但并非 DBA 不可篡改存储。正式环境仍需限制数据库权限，并将链头检查点独立备份到异地。"
    type="warning"
    :closable="false"
    show-icon
    class="mb-20"
  />

  <el-card v-if="auditResult" shadow="never" class="panel-card">
    <div class="flex items-center justify-between">
      <div>
        <strong>最近一次审计链验证</strong>
        <p class="muted">扫描事件：{{ auditResult.scanned }}；异常事件：{{ auditResult.broken_event_id ?? '无' }}；原因：{{ auditResult.reason || '无' }}</p>
      </div>
      <el-tag :type="auditResult.valid ? 'success' : 'danger'">{{ auditResult.valid ? '验证通过' : '发现异常' }}</el-tag>
    </div>
  </el-card>

  <el-card shadow="never" class="panel-card">
    <div class="flex items-center justify-between mb-16">
      <h3 class="section-title">调整申请记录</h3>
      <div class="flex gap-2">
        <el-select v-model="statusFilter" style="width: 150px" @change="loadRequests">
          <el-option label="待审批" value="pending" />
          <el-option label="已入账" value="applied" />
          <el-option label="已拒绝" value="rejected" />
          <el-option label="全部" value="" />
        </el-select>
        <el-button :loading="loading" @click="loadRequests">刷新</el-button>
      </div>
    </div>
    <el-table :data="rows" v-loading="loading" row-key="id">
      <el-table-column prop="id" label="申请 ID" width="90" />
      <el-table-column prop="tenant_id" label="租户" width="90" />
      <el-table-column label="钱包类型" min-width="140">
        <template #default="{ row }">{{ formatWalletType(row.wallet_type) }}</template>
      </el-table-column>
      <el-table-column prop="wallet_id" label="钱包 ID" width="100" />
      <el-table-column label="调整金额" min-width="210">
        <template #default="{ row }">{{ formatDelta(row) }}</template>
      </el-table-column>
      <el-table-column prop="reason" label="调整原因" min-width="240" show-overflow-tooltip />
      <el-table-column prop="evidence_ref" label="证据引用" min-width="180" show-overflow-tooltip />
      <el-table-column label="状态" width="110">
        <template #default="{ row }">
          <el-tag :type="row.status === 'applied' ? 'success' : row.status === 'pending' ? 'warning' : 'info'">
            {{ row.status === 'pending' ? '待审批' : row.status === 'applied' ? '已入账' : '已拒绝' }}
          </el-tag>
        </template>
      </el-table-column>
      <el-table-column label="操作" width="180" fixed="right">
        <template #default="{ row }">
          <template v-if="row.status === 'pending'">
            <el-button link type="success" @click="approveRequest(row)">批准</el-button>
            <el-button link type="danger" @click="rejectRequest(row)">拒绝</el-button>
          </template>
          <span v-else class="muted">—</span>
        </template>
      </el-table-column>
      <el-table-column prop="created_at" label="创建时间" min-width="170" />
      <template #empty><el-empty description="暂无调整申请" /></template>
    </el-table>
  </el-card>

  <el-dialog v-model="dialogVisible" title="新建账务调整申请" width="620px" destroy-on-close>
    <el-form label-position="top">
      <div class="grid grid-cols-2 gap-3">
        <el-form-item label="租户 ID" required>
          <el-input-number v-model="form.tenant_id" :min="1" :precision="0" class="w-full" />
        </el-form-item>
        <el-form-item label="钱包 ID" required>
          <el-input-number v-model="form.wallet_id" :min="1" :precision="0" class="w-full" />
        </el-form-item>
      </div>
      <el-form-item label="钱包类型">
        <el-radio-group v-model="form.wallet_type" @change="form.amount_delta = ''; form.available_delta = ''; form.frozen_delta = '0.0000'">
          <el-radio-button value="group_u">群 U 钱包</el-radio-button>
          <el-radio-button value="service">SaaS 服务钱包</el-radio-button>
        </el-radio-group>
      </el-form-item>
      <template v-if="form.wallet_type === 'group_u'">
        <el-form-item label="可用余额调整（可正可负）">
          <el-input v-model="form.available_delta" placeholder="例如 2.5000 或 -1.0000" />
        </el-form-item>
        <el-form-item label="冻结余额调整（可正可负）">
          <el-input v-model="form.frozen_delta" placeholder="例如 0.0000 或 -1.0000" />
        </el-form-item>
      </template>
      <el-form-item v-else label="SaaS 余额调整（可正可负）" required>
        <el-input v-model="form.amount_delta" placeholder="例如 5.0000 或 -3.0000" />
      </el-form-item>
      <el-form-item label="调整原因（10–1000 字）" required>
        <el-input v-model="form.reason" type="textarea" :rows="3" maxlength="1000" show-word-limit />
      </el-form-item>
      <el-form-item label="证据引用">
        <el-input v-model="form.evidence_ref" placeholder="工单编号、支付凭证或内部证据地址" maxlength="255" />
      </el-form-item>
      <el-form-item label="幂等键">
        <el-input v-model="form.idempotency_key" maxlength="160" />
      </el-form-item>
    </el-form>
    <template #footer>
      <el-button @click="dialogVisible = false">取消</el-button>
      <el-button type="primary" :loading="submitting" @click="submitRequest">提交待审批</el-button>
    </template>
  </el-dialog>
</template>
