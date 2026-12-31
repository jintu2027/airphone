<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { ElMessage, ElMessageBox } from 'element-plus'
import { api } from '../api/client'
import { useAuthStore } from '../stores/auth'

interface TenantRow {
  id: number
  name: string
  status: 'active' | 'suspended'
  created_at: string
}

const auth = useAuthStore()
const rows = ref<TenantRow[]>([])
const loading = ref(false)
const creating = ref(false)
const dialogVisible = ref(false)
const tenantName = ref('')
const page = ref(1)
const total = ref(0)
const canCreate = computed(() => Boolean(auth.user?.is_super_admin))
const quotaDialogVisible = ref(false)
const quotaSaving = ref(false)
const quotaTenant = ref<TenantRow | null>(null)
const quotaForm = reactive({
  max_bots: null as number | null,
  max_groups: null as number | null,
  max_admins: null as number | null,
  max_auto_schedules: null as number | null,
  reason: '',
})

async function loadTenants(): Promise<void> {
  loading.value = true
  try {
    if (!auth.user && auth.isAuthenticated) await auth.loadUser()
    const { data } = await api.get('/admin/tenants', { params: { page: page.value } })
    rows.value = data.data.data as TenantRow[]
    total.value = data.data.total as number
  } catch (error: unknown) {
    const message = (error as { response?: { data?: { message?: string } } }).response?.data?.message
    ElMessage.error(message || '租户列表加载失败')
  } finally {
    loading.value = false
  }
}

async function openQuotaDialog(row: TenantRow): Promise<void> {
  try {
    const { data } = await api.get(`/admin/tenants/${row.id}/quotas`)
    quotaTenant.value = row
    quotaForm.max_bots = data.data.max_bots === null ? null : Number(data.data.max_bots)
    quotaForm.max_groups = data.data.max_groups === null ? null : Number(data.data.max_groups)
    quotaForm.max_admins = data.data.max_admins === null ? null : Number(data.data.max_admins)
    quotaForm.max_auto_schedules = data.data.max_auto_schedules === null ? null : Number(data.data.max_auto_schedules)
    quotaForm.reason = ''
    quotaDialogVisible.value = true
  } catch (error: unknown) {
    const message = (error as { response?: { data?: { message?: string } } }).response?.data?.message
    ElMessage.error(message || '租户配额加载失败')
  }
}

async function saveQuotas(): Promise<void> {
  if (!quotaTenant.value || quotaForm.reason.trim().length < 10) {
    ElMessage.warning('请填写至少 10 个字符的配额调整原因')
    return
  }
  quotaSaving.value = true
  try {
    await api.put(`/admin/tenants/${quotaTenant.value.id}/quotas`, {
      max_bots: quotaForm.max_bots,
      max_groups: quotaForm.max_groups,
      max_admins: quotaForm.max_admins,
      max_auto_schedules: quotaForm.max_auto_schedules,
      reason: quotaForm.reason.trim(),
    })
    ElMessage.success('租户配额已更新')
    quotaDialogVisible.value = false
  } catch (error: unknown) {
    const message = (error as { response?: { data?: { message?: string } } }).response?.data?.message
    ElMessage.error(message || '租户配额更新失败')
  } finally {
    quotaSaving.value = false
  }
}

async function changeTenantStatus(row: TenantRow): Promise<void> {
  const nextStatus = row.status === 'active' ? 'suspended' : 'active'
  const action = nextStatus === 'suspended' ? '暂停' : '恢复'
  try {
    const result = await ElMessageBox.prompt(
      `请输入至少 10 个字符的${action}原因。暂停后将阻止新红包和自动红包派发，但已发出的红包仍可领取或撤销。`,
      `${action}租户：${row.name}`,
      {
        inputType: 'textarea',
        inputValidator: (value: string) => value.trim().length >= 10 || '原因至少需要 10 个字符',
        confirmButtonText: `确认${action}`,
        cancelButtonText: '取消',
        type: nextStatus === 'suspended' ? 'warning' : 'info',
      },
    )
    await api.patch(`/admin/tenants/${row.id}/status`, {
      status: nextStatus,
      reason: result.value,
    })
    ElMessage.success(`租户已${action}`)
    await loadTenants()
  } catch (error: unknown) {
    if (error === 'cancel' || error === 'close') return
    const message = (error as { response?: { data?: { message?: string } } }).response?.data?.message
    ElMessage.error(message || `${action}租户失败`)
  }
}

async function createTenant(): Promise<void> {
  if (tenantName.value.trim().length < 2) return
  creating.value = true
  try {
    await api.post('/admin/tenants', { name: tenantName.value.trim() })
    ElMessage.success('租户创建成功')
    tenantName.value = ''
    dialogVisible.value = false
    page.value = 1
    await loadTenants()
  } catch (error: unknown) {
    const message = (error as { response?: { data?: { message?: string } } }).response?.data?.message
    ElMessage.error(message || '创建租户失败')
  } finally {
    creating.value = false
  }
}

onMounted(loadTenants)
</script>

<template>
  <section class="page-heading">
    <div>
      <div class="eyebrow">TENANT MANAGEMENT</div>
      <h1>租户管理</h1>
      <p>按租户隔离管理员权限与业务资源。</p>
    </div>
    <el-button v-if="canCreate" type="primary" @click="dialogVisible = true">创建租户</el-button>
  </section>

  <el-card shadow="never" class="panel-card">
    <el-table :data="rows" v-loading="loading" row-key="id">
      <el-table-column prop="id" label="租户 ID" width="110" />
      <el-table-column prop="name" label="租户名称" min-width="180" />
      <el-table-column label="状态" width="130">
        <template #default="{ row }">
          <el-tag :type="row.status === 'active' ? 'success' : 'info'">
            {{ row.status === 'active' ? '正常' : '已暂停' }}
          </el-tag>
        </template>
      </el-table-column>
      <el-table-column prop="created_at" label="创建时间" min-width="190" />
      <el-table-column v-if="canCreate" label="操作" width="140" fixed="right">
        <template #default="{ row }">
          <el-button link @click="openQuotaDialog(row)">资源配额</el-button>
          <el-button
            link
            :type="row.status === 'active' ? 'warning' : 'success'"
            @click="changeTenantStatus(row)"
          >
            {{ row.status === 'active' ? '暂停租户' : '恢复租户' }}
          </el-button>
        </template>
      </el-table-column>
      <template #empty>
        <el-empty description="暂无租户数据" />
      </template>
    </el-table>
    <div class="table-pagination">
      <el-pagination
        v-model:current-page="page"
        :page-size="25"
        :total="total"
        layout="total, prev, pager, next"
        @current-change="loadTenants"
      />
    </div>
  </el-card>

  <el-dialog v-model="quotaDialogVisible" :title="`资源配额：${quotaTenant?.name || ''}`" width="min(560px, 92vw)">
    <el-alert
      title="留空表示不限量。配额会在创建机器人、绑定群组、创建管理员和新建自动红包计划时生效。"
      type="info"
      :closable="false"
      class="mb-16"
    />
    <el-form label-position="top">
      <div class="grid grid-cols-2 gap-3">
        <el-form-item label="机器人数量上限">
          <el-input-number v-model="quotaForm.max_bots" :min="1" :max="1000000" :precision="0" clearable class="w-full" />
        </el-form-item>
        <el-form-item label="群组数量上限">
          <el-input-number v-model="quotaForm.max_groups" :min="1" :max="1000000" :precision="0" clearable class="w-full" />
        </el-form-item>
        <el-form-item label="管理员数量上限">
          <el-input-number v-model="quotaForm.max_admins" :min="1" :max="1000000" :precision="0" clearable class="w-full" />
        </el-form-item>
        <el-form-item label="自动红包计划上限">
          <el-input-number v-model="quotaForm.max_auto_schedules" :min="1" :max="1000000" :precision="0" clearable class="w-full" />
        </el-form-item>
      </div>
      <el-form-item label="调整原因（10–1000 字）" required>
        <el-input v-model="quotaForm.reason" type="textarea" :rows="3" maxlength="1000" show-word-limit />
      </el-form-item>
    </el-form>
    <template #footer>
      <el-button @click="quotaDialogVisible = false">取消</el-button>
      <el-button type="primary" :loading="quotaSaving" :disabled="quotaForm.reason.trim().length < 10" @click="saveQuotas">保存配额</el-button>
    </template>
  </el-dialog>

  <el-dialog v-model="dialogVisible" title="创建租户" width="min(440px, 92vw)">
    <el-form label-position="top" @submit.prevent="createTenant">
      <el-form-item label="租户名称">
        <el-input v-model="tenantName" maxlength="120" show-word-limit placeholder="请输入租户名称" />
      </el-form-item>
    </el-form>
    <template #footer>
      <el-button @click="dialogVisible = false">取消</el-button>
      <el-button type="primary" :loading="creating" :disabled="tenantName.trim().length < 2" @click="createTenant">创建</el-button>
    </template>
  </el-dialog>
</template>
