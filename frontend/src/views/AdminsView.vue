<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { ElMessage, ElMessageBox } from 'element-plus'
import { api } from '../api/client'
import { useAuthStore } from '../stores/auth'

interface RoleRow { id: number; name: string; code: string; is_system: boolean }
interface AdminRow {
  id: number; tenant_id: number; name: string; email: string
  is_active: boolean; mfa_enabled: boolean; last_login_at: string | null
  created_at: string; roles: string[]
}

const auth = useAuthStore()
const rows = ref<AdminRow[]>([])
const roles = ref<RoleRow[]>([])
const loading = ref(false)
const saving = ref(false)
const dialogVisible = ref(false)
const page = ref(1)
const total = ref(0)
const tenantId = ref<number | undefined>()
const form = reactive({ name: '', email: '', password: '', role_ids: [] as number[] })
const isSuperAdmin = computed(() => Boolean(auth.user?.is_super_admin))

async function load(): Promise<void> {
  if (isSuperAdmin.value && !tenantId.value) {
    rows.value = []
    roles.value = []
    return
  }
  loading.value = true
  try {
    if (!auth.user && auth.isAuthenticated) await auth.loadUser()
    const params: Record<string, number> = { page: page.value }
    if (isSuperAdmin.value && tenantId.value) params.tenant_id = tenantId.value
    const [adminsResponse, rolesResponse] = await Promise.all([
      api.get('/admin/admins', { params }),
      api.get('/admin/roles', { params }),
    ])
    rows.value = adminsResponse.data.data.data as AdminRow[]
    total.value = adminsResponse.data.data.total as number
    roles.value = rolesResponse.data.data as RoleRow[]
  } catch (error: unknown) {
    const message = (error as { response?: { data?: { message?: string } } }).response?.data?.message
    ElMessage.error(message || '管理员数据加载失败')
  } finally {
    loading.value = false
  }
}

function openCreate(): void {
  form.name = ''
  form.email = ''
  form.password = ''
  form.role_ids = []
  dialogVisible.value = true
}

async function createAdmin(): Promise<void> {
  if (form.name.trim().length < 2 || !form.email.trim() || form.password.length < 14 || form.role_ids.length < 1) return
  saving.value = true
  try {
    const payload: Record<string, unknown> = {
      name: form.name.trim(), email: form.email.trim(), password: form.password, role_ids: form.role_ids,
    }
    if (isSuperAdmin.value) payload.tenant_id = tenantId.value
    await api.post('/admin/admins', payload)
    ElMessage.success('管理员账号已创建')
    dialogVisible.value = false
    await load()
  } catch (error: unknown) {
    const message = (error as { response?: { data?: { message?: string } } }).response?.data?.message
    ElMessage.error(message || '创建管理员失败')
  } finally {
    saving.value = false
  }
}

async function toggleStatus(row: AdminRow): Promise<void> {
  const next = !row.is_active
  try {
    await ElMessageBox.confirm(
      next ? `确认启用管理员 ${row.email}？` : `确认停用管理员 ${row.email}？现有登录令牌会被撤销。`,
      next ? '启用管理员' : '停用管理员',
      { type: 'warning' },
    )
    const payload: Record<string, unknown> = { is_active: next }
    if (isSuperAdmin.value) payload.tenant_id = tenantId.value
    await api.patch(`/admin/admins/${row.id}/status`, payload)
    ElMessage.success(next ? '管理员已启用' : '管理员已停用')
    await load()
  } catch (error: unknown) {
    if (error !== 'cancel' && error !== 'close') {
      const message = (error as { response?: { data?: { message?: string } } }).response?.data?.message
      ElMessage.error(message || '更新管理员状态失败')
    }
  }
}

onMounted(async () => {
  if (!auth.user && auth.isAuthenticated) await auth.loadUser()
  if (!isSuperAdmin.value) await load()
})
</script>

<template>
  <section class="page-heading">
    <div>
      <div class="eyebrow">ADMINISTRATOR ACCESS</div>
      <h1>管理员管理</h1>
      <p>创建租户管理员、分配角色并控制账号访问状态。</p>
    </div>
    <div class="heading-actions">
      <el-input-number v-if="isSuperAdmin" v-model="tenantId" :min="1" :precision="0" placeholder="租户 ID" controls-position="right" />
      <el-button v-if="isSuperAdmin" @click="page = 1; load()">加载租户</el-button>
      <el-button v-if="!isSuperAdmin || tenantId" type="primary" @click="openCreate">创建管理员</el-button>
    </div>
  </section>

  <el-alert
    title="新管理员初始密码至少 14 位。请通过安全渠道交付，并要求管理员首次登录后启用 MFA；停用账号会撤销其现有 Sanctum 令牌。"
    type="warning"
    :closable="false"
    show-icon
    class="mb-20"
  />

  <el-card shadow="never" class="panel-card">
    <el-table :data="rows" v-loading="loading" row-key="id">
      <el-table-column prop="id" label="管理员 ID" width="110" />
      <el-table-column label="管理员" min-width="200">
        <template #default="{ row }">
          <div class="cell-title">{{ row.name }}</div>
          <div class="muted">{{ row.email }}</div>
        </template>
      </el-table-column>
      <el-table-column label="角色" min-width="180">
        <template #default="{ row }">
          <el-tag v-for="role in row.roles" :key="role" size="small" class="role-tag">{{ role }}</el-tag>
        </template>
      </el-table-column>
      <el-table-column label="MFA" width="90">
        <template #default="{ row }">
          <el-tag :type="row.mfa_enabled ? 'success' : 'warning'">{{ row.mfa_enabled ? '已启用' : '未启用' }}</el-tag>
        </template>
      </el-table-column>
      <el-table-column label="状态" width="100">
        <template #default="{ row }">
          <el-tag :type="row.is_active ? 'success' : 'info'">{{ row.is_active ? '正常' : '已停用' }}</el-tag>
        </template>
      </el-table-column>
      <el-table-column prop="last_login_at" label="最近登录" min-width="180" />
      <el-table-column label="操作" width="100" fixed="right">
        <template #default="{ row }">
          <el-button :type="row.is_active ? 'danger' : 'primary'" link @click="toggleStatus(row)">
            {{ row.is_active ? '停用' : '启用' }}
          </el-button>
        </template>
      </el-table-column>
      <template #empty><el-empty :description="isSuperAdmin && !tenantId ? '请先输入租户 ID' : '暂无管理员数据'" /></template>
    </el-table>
    <div class="table-pagination">
      <el-pagination v-model:current-page="page" :page-size="25" :total="total" layout="total, prev, pager, next" @current-change="load" />
    </div>
  </el-card>

  <el-dialog v-model="dialogVisible" title="创建管理员" width="min(560px, 94vw)">
    <el-form label-position="top">
      <el-form-item label="姓名"><el-input v-model="form.name" maxlength="120" /></el-form-item>
      <el-form-item label="登录邮箱"><el-input v-model="form.email" type="email" autocomplete="off" /></el-form-item>
      <el-form-item label="初始密码">
        <el-input v-model="form.password" type="password" show-password autocomplete="new-password" />
        <div class="form-hint">至少 14 位；创建后请通过安全渠道交付。</div>
      </el-form-item>
      <el-form-item label="分配角色">
        <el-select v-model="form.role_ids" multiple filterable class="full-width" placeholder="选择一个或多个角色">
          <el-option v-for="role in roles" :key="role.id" :label="role.name" :value="role.id" :disabled="role.code === 'platform-super-admin'" />
        </el-select>
      </el-form-item>
    </el-form>
    <template #footer>
      <el-button @click="dialogVisible = false">取消</el-button>
      <el-button type="primary" :loading="saving" :disabled="form.name.trim().length < 2 || form.password.length < 14 || !form.email.trim() || !form.role_ids.length" @click="createAdmin">创建账号</el-button>
    </template>
  </el-dialog>
</template>
