<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { ElMessage } from 'element-plus'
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
