import { createRouter, createWebHistory } from 'vue-router'
import DashboardView from './views/DashboardView.vue'
import TenantsView from './views/TenantsView.vue'
import BotsView from './views/BotsView.vue'

export default createRouter({
  history: createWebHistory(),
  routes: [
    { path: '/', redirect: '/dashboard' },
    { path: '/dashboard', component: DashboardView },
    { path: '/tenants', component: TenantsView },
    { path: '/bots', component: BotsView },
  ],
})
