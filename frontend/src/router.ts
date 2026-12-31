import { createRouter, createWebHistory } from 'vue-router'
import DashboardView from './views/DashboardView.vue'
import TenantsView from './views/TenantsView.vue'
import BotsView from './views/BotsView.vue'
import GroupsView from './views/GroupsView.vue'
import GroupMembersView from './views/GroupMembersView.vue'
import BillingView from './views/BillingView.vue'
import ServicePlansView from './views/ServicePlansView.vue'
import LoginView from './views/LoginView.vue'
import SecurityView from './views/SecurityView.vue'
import AdminsView from './views/AdminsView.vue'
import RolesView from './views/RolesView.vue'
import OperationsView from './views/OperationsView.vue'
import LedgerAdjustmentsView from './views/LedgerAdjustmentsView.vue'
import AuditLogView from './views/AuditLogView.vue'
import OutboxView from './views/OutboxView.vue'

const router = createRouter({
  history: createWebHistory(),
  routes: [
    { path: '/login', component: LoginView },
    { path: '/', redirect: '/dashboard' },
    { path: '/dashboard', component: DashboardView, meta: { requiresAuth: true } },
    { path: '/tenants', component: TenantsView, meta: { requiresAuth: true } },
    { path: '/bots', component: BotsView, meta: { requiresAuth: true } },
    { path: '/groups', component: GroupsView, meta: { requiresAuth: true } },
    { path: '/groups/:groupId/members', component: GroupMembersView, meta: { requiresAuth: true } },
    { path: '/billing', component: BillingView, meta: { requiresAuth: true } },
    { path: '/billing/plans', component: ServicePlansView, meta: { requiresAuth: true } },
    { path: '/admins', component: AdminsView, meta: { requiresAuth: true } },
    { path: '/roles', component: RolesView, meta: { requiresAuth: true } },
    { path: '/operations', component: OperationsView, meta: { requiresAuth: true } },
    { path: '/operations/adjustments', component: LedgerAdjustmentsView, meta: { requiresAuth: true } },
    { path: '/operations/audit', component: AuditLogView, meta: { requiresAuth: true } },
    { path: '/operations/outbox', component: OutboxView, meta: { requiresAuth: true } },
    { path: '/security', component: SecurityView, meta: { requiresAuth: true } },
  ],
})

router.beforeEach((to) => {
  const hasSession = localStorage.getItem('airphone_admin_session') === '1'
  if (to.meta.requiresAuth && !hasSession) return '/login'
  if (to.path === '/login' && hasSession) return '/dashboard'
})

export default router
