<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useAuthStore } from './stores/auth'

const route = useRoute()
const router = useRouter()
const auth = useAuthStore()
const collapsed = ref(false)
const allMenu = [
  { path: '/dashboard', label: '总览', icon: 'DataLine', permission: 'dashboard.view' },
  { path: '/tenants', label: '租户管理', icon: 'OfficeBuilding', permission: 'tenants.view' },
  { path: '/bots', label: 'Telegram Bot', icon: 'ChatDotRound', permission: 'bots.view' },
  { path: '/groups', label: '群组管理', icon: 'UserFilled', permission: 'groups.view' },
  { path: '/billing', label: '服务计费', icon: 'Money', permission: 'billing.view' },
  { path: '/admins', label: '管理员管理', icon: 'UserFilled', permission: 'admins.manage' },
  { path: '/roles', label: '角色与权限', icon: 'Lock', permission: 'admins.manage' },
  { path: '/operations', label: '账务对账', icon: 'DataLine', permission: 'super-admin' },
  { path: '/operations/adjustments', label: '账务调整审批', icon: 'Money', permission: 'super-admin' },
  { path: '/operations/audit', label: '管理员操作审计', icon: 'Document', permission: 'super-admin' },
  { path: '/operations/outbox', label: 'Outbox 异常处理', icon: 'ChatDotRound', permission: 'groups.view' },
  { path: '/security', label: '账户安全', icon: 'Lock', permission: '' },
]
const menu = computed(() => allMenu.filter((item) => {
  if (item.permission === '') return true
  if (item.permission === 'super-admin') return Boolean(auth.user?.is_super_admin)
  if (auth.user?.is_super_admin) return true
  return Boolean(auth.user?.permissions.includes(item.permission))
}))

onMounted(async () => {
  if (auth.isAuthenticated && !auth.user) {
    try {
      await auth.loadUser()
    } catch {
      auth.clearSession()
      await router.replace('/login')
    }
  }
  if (auth.user && !auth.user.mfa_enabled && route.path !== '/security') {
    await router.replace('/security')
  }
})

async function logout(): Promise<void> {
  await auth.logout()
  await router.replace('/login')
}
</script>

<template>
  <router-view v-if="route.path === '/login'" />
  <el-container v-else class="app-shell">
    <el-aside :width="collapsed ? '76px' : '236px'" class="sidebar">
      <div class="brand">
        <div class="brand-mark">A</div>
        <span v-if="!collapsed">AIRPHONE</span>
      </div>
      <div class="nav-caption" v-if="!collapsed">平台管理</div>
      <el-menu :default-active="route.path" :collapse="collapsed" class="side-menu" router>
        <el-menu-item v-for="item in menu" :key="item.path" :index="item.path">
          <el-icon>
            <DataLine v-if="item.icon === 'DataLine'" />
            <OfficeBuilding v-else-if="item.icon === 'OfficeBuilding'" />
            <ChatDotRound v-else-if="item.icon === 'ChatDotRound'" />
            <UserFilled v-else-if="item.icon === 'UserFilled'" />
            <Money v-else-if="item.icon === 'Money'" />
            <Document v-else-if="item.icon === 'Document'" />
            <Lock v-else />
          </el-icon>
          <template #title>{{ item.label }}</template>
        </el-menu-item>
      </el-menu>
      <div class="sidebar-footer" v-if="!collapsed">
        <span class="status-dot"></span>
        <span>开发预览环境</span>
      </div>
    </el-aside>
    <el-container>
      <el-header class="topbar">
        <div class="topbar-left">
          <el-button text circle @click="collapsed = !collapsed">
            <el-icon><Expand v-if="collapsed" /><Fold v-else /></el-icon>
          </el-button>
          <span class="breadcrumb">平台控制台 <span>/</span> {{ menu.find(x => x.path === route.path)?.label || '页面' }}</span>
        </div>
        <div class="topbar-right">
          <el-tag type="warning" effect="plain">Preview</el-tag>
          <span class="user-label">{{ auth.user?.name || auth.user?.email || '管理员' }}</span>
          <el-button text @click="logout">退出</el-button>
          <el-avatar :size="30">A</el-avatar>
        </div>
      </el-header>
      <el-main class="main-content">
        <router-view />
      </el-main>
    </el-container>
  </el-container>
</template>
