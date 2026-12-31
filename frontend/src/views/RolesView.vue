<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { ElMessage, ElMessageBox } from 'element-plus'
import { api } from '../api/client'
import { useAuthStore } from '../stores/auth'

interface PermissionRow { id: number; code: string; name: string; group_name: string }
interface RoleRow { id: number; tenant_id: number | null; code: string; name: string; description: string | null; is_system: boolean; permission_codes: string[] }

const auth = useAuthStore()
const roles = ref<RoleRow[]>([])
const permissions = ref<PermissionRow[]>([])
const loading = ref(false)
const saving = ref(false)
const dialogVisible = ref(false)
const tenantId = ref<number | undefined>()
const editingId = ref<number | null>(null)
const form = reactive({ name: '', description: '', permission_codes: [] as string[] })
const isSuperAdmin = computed(() => Boolean(auth.user?.is_super_admin))
const groupedPermissions = computed(() => permissions.value.reduce((groups, permission) => {
  ;(groups[permission.group_name] ||= []).push(permission)
  return groups
}, {} as Record<string, PermissionRow[]>))

async function load(): Promise<void> {
  if (isSuperAdmin.value && !tenantId.value) {
    roles.value = []
    permissions.value = []
    return
  }
  loading.value = true
  try {
    if (!auth.user && auth.isAuthenticated) await auth.loadUser()
    const params: Record<string, number> = {}
    if (isSuperAdmin.value && tenantId.value) params.tenant_id = tenantId.value
    const [rolesResponse, permissionsResponse] = await Promise.all([
      api.get('/admin/roles', { params }),
      api.get('/admin/permissions'),
    ])
    roles.value = rolesResponse.data.data as RoleRow[]
    permissions.value = permissionsResponse.data.data as PermissionRow[]
  } catch (error: unknown) {
    const message = (error as { response?: { data?: { message?: string } } }).response?.data?.message
    ElMessage.error(message || '角色权限加载失败')
  } finally {
    loading.value = false
  }
}

function openCreate(): void {
  editingId.value = null
  form.name = ''
  form.description = ''
  form.permission_codes = []
  dialogVisible.value = true
}

function openEdit(role: RoleRow): void {
  editingId.value = role.id
  form.name = role.name
  form.description = role.description || ''
  form.permission_codes = [...role.permission_codes]
  dialogVisible.value = true
}

async function saveRole(): Promise<void> {
  if (form.name.trim().length < 2 || !form.permission_codes.length) return
  saving.value = true
  try {
    const payload: Record<string, unknown> = {
      name: form.name.trim(), description: form.description.trim(), permission_codes: form.permission_codes,
    }
    if (isSuperAdmin.value) payload.tenant_id = tenantId.value
    if (editingId.value) await api.put(`/admin/roles/${editingId.value}`, payload)
    else await api.post('/admin/roles', payload)
    ElMessage.success(editingId.value ? '角色已更新' : '自定义角色已创建')
    dialogVisible.value = false
    await load()
  } catch (error: unknown) {
    const message = (error as { response?: { data?: { message?: string } } }).response?.data?.message
    ElMessage.error(message || '保存角色失败')
  } finally {
    saving.value = false
  }
}

async function deleteRole(role: RoleRow): Promise<void> {
  try {
    await ElMessageBox.confirm(`确认删除自定义角色「${role.name}」？`, '删除角色', { type: 'warning' })
    const params = isSuperAdmin.value ? { tenant_id: tenantId.value } : {}
    await api.delete(`/admin/roles/${role.id}`, { params })
    ElMessage.success('角色已删除')
    await load()
  } catch (error: unknown) {
    if (error !== 'cancel' && error !== 'close') {
      const message = (error as { response?: { data?: { message?: string } } }).response?.data?.message
      ElMessage.error(message || '删除角色失败')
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
      <div class="eyebrow">ROLE BASED ACCESS CONTROL</div>
      <h1>角色与权限</h1>
      <p>管理系统预置角色，并按权限代码创建租户自定义角色。</p>
    </div>
    <div class="heading-actions">
      <el-input-number v-if="isSuperAdmin" v-model="tenantId" :min="1" :precision="0" placeholder="租户 ID" controls-position="right" />
      <el-button v-if="isSuperAdmin" @click="load">加载租户</el-button>
      <el-button v-if="!isSuperAdmin || tenantId" type="primary" @click="openCreate">创建自定义角色</el-button>
    </div>
  </section>

  <el-card shadow="never" class="panel-card">
    <el-table :data="roles" v-loading="loading" row-key="id">
      <el-table-column prop="name" label="角色名称" min-width="180" />
      <el-table-column prop="code" label="角色代码" min-width="210" />
      <el-table-column label="类型" width="120">
        <template #default="{ row }">
          <el-tag :type="row.is_system ? 'info' : 'success'">{{ row.is_system ? '系统预置' : '自定义' }}</el-tag>
        </template>
      </el-table-column>
      <el-table-column label="权限数" width="100">
        <template #default="{ row }">{{ row.permission_codes.length }}</template>
      </el-table-column>
      <el-table-column prop="description" label="说明" min-width="180" />
      <el-table-column label="操作" width="150" fixed="right">
        <template #default="{ row }">
          <template v-if="!row.is_system">
            <el-button type="primary" link @click="openEdit(row)">编辑</el-button>
            <el-button type="danger" link @click="deleteRole(row)">删除</el-button>
          </template>
          <span v-else class="muted">不可修改</span>
        </template>
      </el-table-column>
      <template #empty><el-empty :description="isSuperAdmin && !tenantId ? '请先输入租户 ID' : '暂无角色'" /></template>
    </el-table>
  </el-card>

  <el-dialog v-model="dialogVisible" :title="editingId ? '编辑自定义角色' : '创建自定义角色'" width="min(760px, 96vw)">
    <el-form label-position="top">
      <el-form-item label="角色名称"><el-input v-model="form.name" maxlength="120" /></el-form-item>
      <el-form-item label="角色说明"><el-input v-model="form.description" type="textarea" :rows="2" maxlength="1000" /></el-form-item>
      <el-form-item label="权限矩阵">
        <div class="permission-groups">
          <div v-for="(items, group) in groupedPermissions" :key="group" class="permission-group">
            <div class="permission-group-title">{{ group }}</div>
            <el-checkbox-group v-model="form.permission_codes">
              <el-checkbox v-for="permission in items" :key="permission.code" :value="permission.code">
                {{ permission.name }}
              </el-checkbox>
            </el-checkbox-group>
          </div>
        </div>
      </el-form-item>
    </el-form>
    <template #footer>
      <el-button @click="dialogVisible = false">取消</el-button>
      <el-button type="primary" :loading="saving" :disabled="form.name.trim().length < 2 || !form.permission_codes.length" @click="saveRole">保存角色</el-button>
    </template>
  </el-dialog>
</template>
