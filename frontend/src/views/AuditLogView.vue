<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { ElMessage } from 'element-plus'
import { api } from '../api/client'

interface AuditEvent {
  id: number
  tenant_id: number | null
  tenant_name: string | null
  actor_admin_id: number | null
  actor_name: string | null
  actor_email: string | null
  action: string
  subject_type: string
  subject_id: string
  details: Record<string, unknown> | string
  previous_hash: string
  event_hash: string
  created_at: string
}

const rows = ref<AuditEvent[]>([])
const loading = ref(false)
const verifying = ref(false)
const page = ref(1)
const total = ref(0)
const tenantId = ref('')
const actorAdminId = ref('')
const action = ref('')
const selected = ref<AuditEvent | null>(null)
const detailsVisible = ref(false)
const chainResult = ref<{ valid: boolean; scanned: number; error?: string } | null>(null)

async function loadEvents(): Promise<void> {
  loading.value = true
  try {
    const params: Record<string, string | number> = { page: page.value }
    if (tenantId.value.trim()) params.tenant_id = tenantId.value.trim()
    if (actorAdminId.value.trim()) params.actor_admin_id = actorAdminId.value.trim()
    if (action.value.trim()) params.action = action.value.trim()
    const { data } = await api.get('/admin/operations/audit-events', { params })
    rows.value = data.data.data as AuditEvent[]
    total.value = Number(data.data.total || 0)
  } catch (error: unknown) {
    const message = (error as { response?: { data?: { message?: string } } }).response?.data?.message
    ElMessage.error(message || '审计历史加载失败')
  } finally {
    loading.value = false
  }
}

async function verifyChain(): Promise<void> {
  verifying.value = true
  try {
    const { data } = await api.get('/admin/operations/audit-chain/verify')
    chainResult.value = data.data
    if (data.data.valid) ElMessage.success(\`审计链验证通过，共检查 \${data.data.scanned} 条事件\`)
    else ElMessage.error(data.data.error || '审计链校验失败')
  } catch (error: unknown) {
    const message = (error as { response?: { data?: { message?: string } } }).response?.data?.message
    ElMessage.error(message || '审计链验证失败')
  } finally {
    verifying.value = false
  }
}

function showDetails(row: AuditEvent): void {
  selected.value = row
  detailsVisible.value = true
}

function detailsText(row: AuditEvent): string {
  if (typeof row.details === 'string') {
    try { return JSON.stringify(JSON.parse(row.details), null, 2) } catch { return row.details }
  }
  return JSON.stringify(row.details || {}, null, 2)
}

onMounted(loadEvents)
</script>

<template>
  <section class="page-heading">
    <div>
      <div class="eyebrow">PLATFORM AUDIT</div>
      <h1>管理员操作审计</h1>
      <p>查询平台敏感操作、操作者、租户范围，并验证审计哈希链。</p>
    </div>
    <div class="flex items-center gap-2">
      <el-tag v-if="chainResult" :type="chainResult.valid ? 'success' : 'danger'">
        {{ chainResult.valid ? \`哈希链有效 · \${chainResult.scanned} 条\` : '哈希链异常' }}
      </el-tag>
      <el-button :loading="verifying" @click="verifyChain">验证审计链</el-button>
      <el-button type="primary" :loading="loading" @click="loadEvents">刷新</el-button>
    </div>
  </section>

  <el-card shadow="never" class="panel-card">
    <div class="flex flex-wrap items-end gap-3 mb-4">
      <el-form-item label="租户 ID" class="mb-0">
        <el-input v-model="tenantId" clearable placeholder="全部租户" style="width: 150px" />
      </el-form-item>
      <el-form-item label="管理员 ID" class="mb-0">
        <el-input v-model="actorAdminId" clearable placeholder="全部管理员" style="width: 150px" />
      </el-form-item>
      <el-form-item label="操作类型" class="mb-0">
        <el-input v-model="action" clearable placeholder="例如 bot.disabled" style="width: 220px" />
      </el-form-item>
      <el-button @click="page = 1; loadEvents()">筛选</el-button>
      <el-button text @click="tenantId = ''; actorAdminId = ''; action = ''; page = 1; loadEvents()">重置</el-button>
    </div>

    <el-table :data="rows" v-loading="loading" row-key="id">
      <el-table-column prop="created_at" label="时间" min-width="180" />
      <el-table-column label="租户" min-width="150">
        <template #default="{ row }">
          <span>{{ row.tenant_name || '平台级' }}</span>
          <span v-if="row.tenant_id" class="muted"> #{{ row.tenant_id }}</span>
        </template>
      </el-table-column>
      <el-table-column label="操作者" min-width="180">
        <template #default="{ row }">
          <div>{{ row.actor_name || '系统/未知' }}</div>
          <div class="muted">{{ row.actor_email || (row.actor_admin_id ? \`管理员 #\${row.actor_admin_id}\` : '') }}</div>
        </template>
      </el-table-column>
      <el-table-column prop="action" label="操作" min-width="190" />
      <el-table-column label="对象" min-width="160">
        <template #default="{ row }">{{ row.subject_type }} #{{ row.subject_id }}</template>
      </el-table-column>
      <el-table-column label="详情" width="100" fixed="right">
        <template #default="{ row }">
          <el-button link type="primary" @click="showDetails(row)">查看</el-button>
        </template>
      </el-table-column>
      <template #empty>
        <el-empty description="暂无审计事件" />
      </template>
    </el-table>
    <div class="table-pagination">
      <el-pagination
        v-model:current-page="page"
        :page-size="50"
        :total="total"
        layout="total, prev, pager, next"
        @current-change="loadEvents"
      />
    </div>
  </el-card>

  <el-dialog v-model="detailsVisible" title="审计事件详情" width="min(760px, 94vw)">
    <template v-if="selected">
      <div class="mb-3">
        <strong>{{ selected.action }}</strong>
        <span class="muted"> · #{{ selected.id }} · {{ selected.created_at }}</span>
      </div>
      <pre class="audit-json">{{ detailsText(selected) }}</pre>
      <div class="hash-row">
        <span>Previous hash</span>
        <code>{{ selected.previous_hash }}</code>
      </div>
      <div class="hash-row">
        <span>Event hash</span>
        <code>{{ selected.event_hash }}</code>
      </div>
    </template>
  </el-dialog>
</template>

<style scoped>
.audit-json {
  max-height: 320px;
  overflow: auto;
  padding: 14px;
  border-radius: 8px;
  background: var(--el-fill-color-light);
  font-size: 12px;
  white-space: pre-wrap;
  overflow-wrap: anywhere;
}
.hash-row {
  display: grid;
  grid-template-columns: 110px minmax(0, 1fr);
  gap: 10px;
  margin-top: 12px;
  font-size: 12px;
}
.hash-row code {
  overflow-wrap: anywhere;
}
.muted {
  color: var(--el-text-color-secondary);
  font-size: 12px;
}
</style>
