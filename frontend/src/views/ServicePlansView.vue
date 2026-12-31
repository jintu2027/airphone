<script setup lang="ts">
import { onMounted, reactive, ref } from 'vue'
import { useRouter } from 'vue-router'
import { ElMessage } from 'element-plus'
import { api } from '../api/client'
import { useAuthStore } from '../stores/auth'

interface RateRow { id: number; meter_code: string; unit_name: string; unit_price: string; billing_unit: string; is_active: boolean }
interface PlanRow { id: number; code: string; name: string; description: string | null; currency: string; status: string; rates: RateRow[] }

const auth = useAuthStore()
const router = useRouter()
const plans = ref<PlanRow[]>([])
const loading = ref(false)
const saving = ref(false)
const planDialog = ref(false)
const rateDialog = ref(false)
const planForm = reactive({ code: '', name: '', description: '', currency: 'USD' })
const rateForm = reactive({ plan_id: 0, meter_code: '', unit_name: '', unit_price: '', billing_unit: '1', is_active: true })
const assignForm = reactive({ tenant_id: undefined as number | undefined, plan_id: undefined as number | undefined })

async function load(): Promise<void> {
  if (!auth.user && auth.isAuthenticated) await auth.loadUser()
  if (!auth.user?.is_super_admin) {
    await router.replace('/billing')
    return
  }
  loading.value = true
  try {
    const { data } = await api.get('/admin/billing/plans')
    plans.value = data.data as PlanRow[]
  } catch (error: unknown) {
    const message = (error as { response?: { data?: { message?: string } } }).response?.data?.message
    ElMessage.error(message || '套餐费率加载失败')
  } finally {
    loading.value = false
  }
}

function openPlan(): void {
  planForm.code = ''
  planForm.name = ''
  planForm.description = ''
  planForm.currency = 'USD'
  planDialog.value = true
}

function openRate(plan: PlanRow, rate?: RateRow): void {
  rateForm.plan_id = plan.id
  rateForm.meter_code = rate?.meter_code || ''
  rateForm.unit_name = rate?.unit_name || ''
  rateForm.unit_price = rate?.unit_price || ''
  rateForm.billing_unit = rate?.billing_unit || '1'
  rateForm.is_active = rate?.is_active ?? true
  rateDialog.value = true
}

async function savePlan(): Promise<void> {
  saving.value = true
  try {
    await api.post('/admin/billing/plans', planForm)
    ElMessage.success('套餐已创建')
    planDialog.value = false
    await load()
  } catch (error: unknown) {
    const message = (error as { response?: { data?: { message?: string } } }).response?.data?.message
    ElMessage.error(message || '创建套餐失败')
  } finally {
    saving.value = false
  }
}

async function saveRate(): Promise<void> {
  if (!rateForm.meter_code.trim() || !rateForm.unit_name.trim() || !/^\d+(\.\d{1,8})?$/.test(rateForm.unit_price) || !/^\d+(\.\d{1,6})?$/.test(rateForm.billing_unit) || Number(rateForm.billing_unit) <= 0) return
  saving.value = true
  try {
    await api.put(`/admin/billing/plans/${rateForm.plan_id}/rates/${encodeURIComponent(rateForm.meter_code)}`, {
      unit_name: rateForm.unit_name, unit_price: rateForm.unit_price, billing_unit: rateForm.billing_unit, is_active: rateForm.is_active,
    })
    ElMessage.success('费率已保存')
    rateDialog.value = false
    await load()
  } catch (error: unknown) {
    const message = (error as { response?: { data?: { message?: string } } }).response?.data?.message
    ElMessage.error(message || '保存费率失败')
  } finally {
    saving.value = false
  }
}

async function assignPlan(): Promise<void> {
  if (!assignForm.tenant_id || !assignForm.plan_id) return
  saving.value = true
  try {
    await api.put(`/admin/billing/tenants/${assignForm.tenant_id}/subscription`, { plan_id: assignForm.plan_id, status: 'active' })
    ElMessage.success('租户套餐已分配')
  } catch (error: unknown) {
    const message = (error as { response?: { data?: { message?: string } } }).response?.data?.message
    ElMessage.error(message || '套餐分配失败')
  } finally {
    saving.value = false
  }
}

async function togglePlan(plan: PlanRow): Promise<void> {
  const status = plan.status === 'active' ? 'disabled' : 'active'
  try {
    await api.patch(`/admin/billing/plans/${plan.id}/status`, { status })
    ElMessage.success(status === 'active' ? '套餐已启用' : '套餐已停用')
    await load()
  } catch (error: unknown) {
    const message = (error as { response?: { data?: { message?: string } } }).response?.data?.message
    ElMessage.error(message || '套餐状态更新失败')
  }
}

onMounted(load)
</script>

<template>
  <section class="page-heading">
    <div>
      <div class="eyebrow">PLANS & METER RATES</div>
      <h1>套餐与费率配置</h1>
      <p>设置用量计量单位和单价，并为租户分配套餐。价格仅按配置值计费。</p>
    </div>
    <div class="heading-actions">
      <el-button @click="router.push('/billing')">返回计费总览</el-button>
      <el-button type="primary" @click="openPlan">创建套餐</el-button>
    </div>
  </section>

  <el-alert title="修改费率只影响之后新产生的用量事件；历史用量保留记录时的单价。停用套餐后不会继续产生新的用量扣费。" type="warning" :closable="false" show-icon class="mb-20" />

  <el-card shadow="never" class="panel-card mb-20">
    <div class="section-heading">
      <div>
        <div class="cell-title">租户套餐分配</div>
        <div class="muted">套餐币种必须与租户服务余额账户币种一致。</div>
      </div>
    </div>
    <div class="assign-toolbar">
      <el-input-number v-model="assignForm.tenant_id" :min="1" :precision="0" placeholder="租户 ID" />
      <el-select v-model="assignForm.plan_id" placeholder="选择套餐" class="plan-select">
        <el-option v-for="plan in plans.filter(item => item.status === 'active')" :key="plan.id" :label="`${plan.name} (${plan.currency})`" :value="plan.id" />
      </el-select>
      <el-button type="primary" :loading="saving" :disabled="!assignForm.tenant_id || !assignForm.plan_id" @click="assignPlan">分配套餐</el-button>
    </div>
  </el-card>

  <div v-loading="loading" class="plan-grid">
    <el-card v-for="plan in plans" :key="plan.id" shadow="never" class="panel-card plan-card">
      <div class="plan-header">
        <div>
          <div class="cell-title">{{ plan.name }}</div>
          <div class="muted">{{ plan.code }} · {{ plan.currency }}</div>
        </div>
        <el-tag :type="plan.status === 'active' ? 'success' : 'info'">{{ plan.status === 'active' ? '启用' : '停用' }}</el-tag>
      </div>
      <p class="plan-description">{{ plan.description || '暂无说明' }}</p>
      <div class="plan-rates-heading">
        <strong>用量费率</strong>
        <el-button type="primary" link @click="openRate(plan)">新增费率</el-button>
      </div>
      <el-table :data="plan.rates" size="small">
        <el-table-column prop="meter_code" label="计量代码" min-width="150" />
        <el-table-column label="单价" width="120">
          <template #default="{ row }">{{ row.unit_price }} / {{ row.billing_unit }} {{ row.unit_name }}</template>
        </el-table-column>
        <el-table-column label="状态" width="80">
          <template #default="{ row }">{{ row.is_active ? '启用' : '停用' }}</template>
        </el-table-column>
        <el-table-column label="操作" width="70">
          <template #default="{ row }"><el-button type="primary" link @click="openRate(plan, row)">编辑</el-button></template>
        </el-table-column>
        <template #empty><el-empty description="尚未配置费率" :image-size="52" /></template>
      </el-table>
      <div class="plan-footer">
        <el-button :type="plan.status === 'active' ? 'danger' : 'primary'" link @click="togglePlan(plan)">{{ plan.status === 'active' ? '停用套餐' : '启用套餐' }}</el-button>
      </div>
    </el-card>
  </div>

  <el-dialog v-model="planDialog" title="创建套餐" width="min(560px, 94vw)">
    <el-form label-position="top">
      <el-form-item label="套餐代码"><el-input v-model="planForm.code" placeholder="例如 business-metered" /></el-form-item>
      <el-form-item label="套餐名称"><el-input v-model="planForm.name" /></el-form-item>
      <el-form-item label="币种"><el-select v-model="planForm.currency"><el-option label="USD" value="USD" /></el-select></el-form-item>
      <el-form-item label="说明"><el-input v-model="planForm.description" type="textarea" :rows="2" /></el-form-item>
    </el-form>
    <template #footer><el-button @click="planDialog = false">取消</el-button><el-button type="primary" :loading="saving" @click="savePlan">创建</el-button></template>
  </el-dialog>

  <el-dialog v-model="rateDialog" title="配置用量费率" width="min(560px, 94vw)">
    <el-form label-position="top">
      <el-form-item label="计量代码"><el-input v-model="rateForm.meter_code" :disabled="plans.find(p => p.id === rateForm.plan_id)?.rates.some(r => r.meter_code === rateForm.meter_code)" placeholder="例如 telegram_update" /></el-form-item>
      <el-form-item label="计量单位名称"><el-input v-model="rateForm.unit_name" placeholder="例如 update" /></el-form-item>
      <el-form-item label="单价"><el-input v-model="rateForm.unit_price" placeholder="例如 0.00250000" /></el-form-item>
      <el-form-item label="计费单位数量"><el-input v-model="rateForm.billing_unit" placeholder="例如 1000" /></el-form-item>
      <el-form-item label="启用费率"><el-switch v-model="rateForm.is_active" /></el-form-item>
    </el-form>
    <template #footer><el-button @click="rateDialog = false">取消</el-button><el-button type="primary" :loading="saving" @click="saveRate">保存费率</el-button></template>
  </el-dialog>
</template>
